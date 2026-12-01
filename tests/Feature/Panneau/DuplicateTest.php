<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Contracts\Repositories\Pages;
use Folklore\Models\Page as PageModel;
use Folklore\Panneau\EntitiesRepository;
use Folklore\Tests\Feature\Panneau\Fixtures\Duplication\DuplicableArticles;
use Folklore\Tests\Feature\Panneau\Fixtures\Duplication\DuplicablePages;
use Folklore\Tests\Feature\Repositories\Fixtures\Article;
use Folklore\Tests\Feature\Repositories\Fixtures\Notes;
use Illuminate\Support\Facades\DB;
use LogicException;
use Panneau\Contracts\Repositories\Duplicable;
use Panneau\Resources\Duplication;
use Panneau\Support\Facade as Panneau;
use RuntimeException;

/**
 * The duplicate of Panneau on Folklore repositories (docs/decisions/0027): the resources that
 * opt in with `duplication()` copy their items through the repository's `duplicateEntity()`.
 */
class DuplicateTest extends StandardResourcesTestCase
{
    private const API = '/panneau/api/resources/';

    protected function setUp(): void
    {
        parent::setUp();

        Panneau::resources([DuplicablePages::class, DuplicableArticles::class]);
    }

    protected function tearDown(): void
    {
        DuplicableArticles::$duplicating = null;

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function storedData(string $id): array
    {
        return json_decode((string) DB::table('pages')->where('id', $id)->value('data'), true);
    }

    private function pivotTable(): string
    {
        return (new PageModel)->medias()->getTable();
    }

    /**
     * The media of a page, by handle and order.
     *
     * @return list<array{int, string, int}>
     */
    private function mediaRows(string $id): array
    {
        return DB::table($this->pivotTable())
            ->where('morphable_id', $id)
            ->orderBy('handle')
            ->orderBy('order')
            ->get()
            ->map(fn (object $row): array => [(int) $row->media_id, (string) $row->handle, (int) $row->order])
            ->all();
    }

    /**
     * A page with blocks, the media of its data and a media attached outside it.
     */
    private function page(): string
    {
        $created = $this->postJson(self::API.'duplicable-pages', [
            'title' => ['fr' => 'À propos', 'en' => 'About'],
            'published' => true,
            'blocks' => [
                ['type' => 'text', 'title' => ['fr' => 'Titre'], 'body' => ['fr' => '<p>Texte</p>']],
                ['type' => 'image', 'image' => ['id' => $this->image('Photo')->uid], 'caption' => ['fr' => 'Légende']],
                ['type' => 'gallery', 'images' => [['id' => $this->image('Un')->uid], ['id' => $this->image('Deux')->uid]]],
            ],
        ])->assertCreated();
        $id = (string) $created->json('data.id');
        PageModel::findOrFail($id)->attachMedia($this->image('Attached'), 'attached');

        return $id;
    }

    public function test_items_can_be_duplicated_only_when_the_resource_opts_in()
    {
        $this->page();

        $this->assertTrue($this->getJson(self::API.'duplicable-pages')->assertOk()->json('data.0.abilities.duplicate'));
        // The standard resource doesn't opt in
        $this->assertFalse($this->getJson(self::API.'pages')->assertOk()->json('data.0.abilities.duplicate'));
        $id = $this->getJson(self::API.'pages')->json('data.0.id');
        $this->postJson(self::API.'pages/'.$id.'/duplicate')->assertForbidden();
        $this->assertSame(1, PageModel::count());
    }

    public function test_a_page_is_duplicated_with_its_blocks_and_its_media()
    {
        $id = $this->page();
        $original = $this->storedData($id);

        $response = $this->postJson(self::API.'duplicable-pages/'.$id.'/duplicate')->assertCreated();

        $copy = (string) $response->json('data.id');
        $this->assertNotSame($id, $copy);
        $response->assertJsonPath('data.title.fr', 'À propos')
            ->assertJsonPath('data.slug.fr', 'a-propos-copy')
            ->assertJsonPath('data.slug.en', 'about-copy')
            ->assertJsonPath('data.published', false)
            ->assertJsonPath('data.blocks.1.caption.fr', 'Légende');
        $stored = $this->storedData($copy);
        $this->assertSame(array_column($original['blocks'], 'type'), array_column($stored['blocks'], 'type'));
        $this->assertSame([], array_intersect(array_column($original['blocks'], 'id'), array_column($stored['blocks'], 'id')));
        $this->assertSame($original['blocks'][2]['images'], $stored['blocks'][2]['images']);
        // The same media, under the same handles and in the same order, none of them copied
        $this->assertCount(4, $this->mediaRows($id));
        $this->assertSame($this->mediaRows($id), $this->mediaRows($copy));
        $this->assertSame(4, (new PageModel)->medias()->getRelated()->newQuery()->count());
        // The original is left as it was
        $this->assertSame($original, $this->storedData($id));
        $this->getJson(self::API.'duplicable-pages/'.$id)->assertJsonPath('data.slug.fr', 'a-propos')->assertJsonPath('data.published', true);
    }

    public function test_the_slugs_of_the_copy_are_free()
    {
        $id = $this->page();
        $this->app->make(Pages::class)->create(['title' => ['fr' => 'Autre'], 'slug' => ['fr' => 'a-propos-copy']]);

        $first = $this->postJson(self::API.'duplicable-pages/'.$id.'/duplicate')->assertCreated();
        $second = $this->postJson(self::API.'duplicable-pages/'.$id.'/duplicate')->assertCreated();

        $first->assertJsonPath('data.slug.fr', 'a-propos-copy-2')->assertJsonPath('data.slug.en', 'about-copy');
        $second->assertJsonPath('data.slug.fr', 'a-propos-copy-3')->assertJsonPath('data.slug.en', 'about-copy-2');
        $this->assertSame($first->json('data.id'), $this->app->make(Pages::class)->findBySlug('a-propos-copy-2', 'fr')?->id());
    }

    public function test_deleting_the_copy_leaves_the_original_its_blocks_and_its_media()
    {
        $id = $this->page();
        $original = $this->storedData($id);
        $rows = $this->mediaRows($id);
        $copy = $this->postJson(self::API.'duplicable-pages/'.$id.'/duplicate')->assertCreated()->json('data.id');

        $this->deleteJson(self::API.'duplicable-pages/'.$copy)->assertNoContent();

        $this->getJson(self::API.'duplicable-pages/'.$copy)->assertNotFound();
        $this->assertSame($original, $this->storedData($id));
        $this->assertSame($rows, $this->mediaRows($id));
        $this->getJson(self::API.'duplicable-pages/'.$id)->assertOk()->assertJsonPath('data.blocks.2.type', 'gallery')->assertJsonCount(2, 'data.blocks.2.images');
    }

    public function test_an_article_is_duplicated_with_a_new_uid_within_the_scope()
    {
        $article = $this->article(['title' => 'Summer', 'status' => 'published']);

        $response = $this->postJson(self::API.'duplicable-articles/'.$article->id().'/duplicate')->assertCreated();

        $copy = Article::query()->where('uid', $response->json('data.id'))->firstOrFail();
        $this->assertNotSame($article->id(), $copy->uid);
        $this->assertSame('Summer', $copy->title);
        $this->assertSame('folklore', $copy->workspace);
        // The duplicating() hook of the resource
        $this->assertSame('draft', $copy->status);
        $response->assertJsonPath('data.status', 'draft');
    }

    public function test_a_unique_value_that_collides_is_a_conflict_and_nothing_is_written()
    {
        $article = $this->article(['title' => 'Summer']);
        DuplicableArticles::$duplicating = function (object $item, object $copy) use ($article): void {
            $copy->getModel()->setAttribute('uid', $article->id());
        };

        $this->postJson(self::API.'duplicable-articles/'.$article->id().'/duplicate')->assertStatus(409);

        $this->assertSame(1, Article::withTrashed()->count());
    }

    public function test_a_failure_in_the_hooks_writes_nothing()
    {
        $this->page();
        $rows = DB::table($this->pivotTable())->count();
        DuplicableArticles::$duplicating = function (): void {
            throw new RuntimeException('The hook failed.');
        };
        $article = $this->article();

        $this->withoutExceptionHandling();
        try {
            $this->postJson(self::API.'duplicable-articles/'.$article->id().'/duplicate');
            $this->fail('The duplicate should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('The hook failed.', $e->getMessage());
        }

        $this->assertSame(1, Article::withTrashed()->count());
        $this->assertSame(1, PageModel::withTrashed()->count());
        $this->assertSame($rows, DB::table($this->pivotTable())->count());
    }

    public function test_the_adapter_is_duplicable_but_a_repository_must_copy_its_entities()
    {
        $adapter = new EntitiesRepository($this->app->make(Notes::class));
        $this->assertInstanceOf(Duplicable::class, $adapter);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('can\'t copy its entities');

        $adapter->checkDuplication(Duplication::make());
    }

    public function test_a_duplication_with_a_relation_the_model_does_not_have_fails_when_it_is_read()
    {
        $adapter = new EntitiesRepository($this->app->make(Pages::class));
        $adapter->checkDuplication(Duplication::make()->relations(['medias']));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"tags"');

        $adapter->checkDuplication(Duplication::make()->relations(['tags']));
    }
}
