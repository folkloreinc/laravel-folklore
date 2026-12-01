<?php

namespace Folklore\Tests\Feature\Repositories;

use Cviebrock\EloquentSluggable\ServiceProvider as SluggableServiceProvider;
use Folklore\Contracts\Entities\Entity;
use Folklore\Contracts\Entities\Page;
use Folklore\Contracts\Repositories\DuplicatesEntities;
use Folklore\Contracts\Repositories\Pages;
use Folklore\Models\Media;
use Folklore\Models\Page as PageModel;
use Folklore\Tests\Feature\Pages\Fixtures\StackBlock;
use Folklore\Tests\Feature\Pages\Fixtures\TextBlock;
use Folklore\Tests\TestCase;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/**
 * The copy of an entity by its repository (`DuplicatesEntities`, docs/decisions/0027), on the
 * pages repository: its data, its blocks with new ids, the media of its references.
 */
class DuplicatesEntitiesTest extends TestCase
{
    protected Pages&DuplicatesEntities $pages;

    protected function getPackageProviders($app)
    {
        return array_merge(parent::getPackageProviders($app), [SluggableServiceProvider::class]);
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('locale.locales', ['fr', 'en']);
        $app['config']->set('app.fallback_locale', 'fr');
        $app['config']->set('site.blocks.types', ['text' => TextBlock::class, 'stack' => StackBlock::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--database' => 'testbench']);
        $this->migrateMediatheque();
        $this->artisan('migrate', [
            '--database' => 'testbench',
            '--path' => __DIR__.'/../../../src/migrations/2021_01_01_000000_create_pages_table.php',
            '--realpath' => true,
        ]);

        $pages = $this->app->make(Pages::class);
        $this->assertInstanceOf(DuplicatesEntities::class, $pages);
        $this->pages = $pages;
    }

    private function media(string $name): Media
    {
        $media = new Media;
        $media->forceFill(['type' => 'image', 'name' => $name, 'status' => 'ready', 'visibility' => 'public'])->save();

        return $media;
    }

    /**
     * The data of a page as stored, without the cast.
     *
     * @return array<string, mixed>
     */
    private function stored(string $id): array
    {
        return json_decode((string) DB::table('pages')->where('id', $id)->value('data'), true);
    }

    /**
     * The ids of the blocks of stored data, at every level.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<string>
     */
    private static function blockIds(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $block) {
            $ids[] = $block['id'];
            $ids = [...$ids, ...self::blockIds($block['blocks'] ?? [])];
        }

        return $ids;
    }

    /**
     * The media rows of a page: media id, handle and order.
     *
     * @return list<array{int, string, int}>
     */
    private function mediaRows(string $id): array
    {
        return DB::table((new PageModel)->medias()->getTable())
            ->where('morphable_type', (new PageModel)->getMorphClass())
            ->where('morphable_id', $id)
            ->orderBy('handle')
            ->orderBy('order')
            ->get()
            ->map(fn (object $row): array => [(int) $row->media_id, (string) $row->handle, (int) $row->order])
            ->all();
    }

    private function original(): Page
    {
        $parent = $this->pages->create(['handle' => 'parent', 'title' => ['fr' => 'Parent']]);

        return $this->pages->create([
            'handle' => 'about',
            'published' => true,
            'parent' => $parent,
            'title' => ['fr' => 'À propos', 'en' => 'About'],
            'image' => $this->media('cover'),
            'blocks' => [
                ['type' => 'text', 'body' => 'First'],
                ['type' => 'text', 'body' => 'Photo', 'image' => $this->media('photo')],
                ['type' => 'stack', 'title' => 'Group', 'blocks' => [
                    ['type' => 'text', 'body' => 'Nested'],
                    ['type' => 'stack', 'blocks' => [['type' => 'text', 'body' => 'Deep', 'image' => $this->media('deep')]]],
                ]],
            ],
        ]);
    }

    public function test_a_page_is_copied_with_its_data_and_new_ids_for_its_blocks_at_every_level()
    {
        $page = $this->original();

        $copy = $this->pages->duplicateEntity($page->id(), ['slug' => ['fr' => 'a-propos-copy', 'en' => 'about-copy']]);

        $this->assertInstanceOf(Page::class, $copy);
        $this->assertNotSame($page->id(), $copy->id());
        $original = $this->stored($page->id());
        $stored = $this->stored($copy->id());
        $this->assertSame($original['title'], $stored['title']);
        $this->assertSame($original['image'], $stored['image']);
        $this->assertSame($original['parent'], $stored['parent']);
        $this->assertSame('Nested', $stored['blocks'][2]['blocks'][0]['body']);
        $this->assertSame($original['blocks'][1]['image'], $stored['blocks'][1]['image']);
        $this->assertSame($original['blocks'][2]['blocks'][1]['blocks'][0]['image'], $stored['blocks'][2]['blocks'][1]['blocks'][0]['image']);
        // Six blocks on three levels, none in common
        $ids = self::blockIds($stored['blocks']);
        $this->assertCount(6, $ids);
        $this->assertCount(6, array_unique($ids));
        $this->assertSame([], array_intersect($ids, self::blockIds($original['blocks'])));
        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('/^blk_[0-9a-z]{26}$/', $id);
        }
        // The original is left as it was
        $this->assertSame($original, $this->stored($page->id()));
    }

    public function test_the_copy_has_the_same_media_with_the_same_handles_and_order()
    {
        $page = $this->original();
        // A media attached by handle, outside the JSON data
        $attached = $this->media('attached');
        $model = PageModel::findOrFail($page->id());
        $model->attachMedia($attached, 'gallery');
        $mediaCount = Media::count();

        $copy = $this->pages->duplicateEntity($page->id(), [], ['medias']);

        $this->assertCount(4, $this->mediaRows($page->id()));
        $this->assertSame($this->mediaRows($page->id()), $this->mediaRows($copy->id()));
        // No media is copied
        $this->assertSame($mediaCount, Media::count());
        $this->assertSame($page->image()?->id(), $copy->image()?->id());
    }

    public function test_without_the_medias_relation_the_copy_has_the_media_of_its_json_data_only()
    {
        $page = $this->original();
        PageModel::findOrFail($page->id())->attachMedia($this->media('attached'), 'gallery');

        $copy = $this->pages->duplicateEntity($page->id());

        $this->assertSame(['json', 'json', 'json'], array_column($this->mediaRows($copy->id()), 1));
    }

    public function test_deleting_the_copy_leaves_the_original_its_blocks_and_its_media()
    {
        $page = $this->original();
        $original = $this->stored($page->id());
        $rows = $this->mediaRows($page->id());
        $copy = $this->pages->duplicateEntity($page->id(), ['slug' => ['fr' => 'a-propos-copy']]);

        $this->assertTrue($this->pages->destroy($copy->id()));

        $this->assertNull($this->pages->findById($copy->id()));
        $this->assertSame($original, $this->stored($page->id()));
        $this->assertSame($rows, $this->mediaRows($page->id()));
        $this->assertSame(3, Media::count());
        $this->assertSame('Nested', $this->pages->findById($page->id())?->blocks()[2]->blocks()[0]->body());
    }

    public function test_the_copy_is_not_published_has_no_handle_and_keeps_its_parent()
    {
        $page = $this->original();

        $copy = $this->pages->duplicateEntity($page->id(), ['slug' => ['fr' => 'a-propos-copy', 'en' => 'about-copy']]);

        $this->assertTrue($page->published());
        $this->assertFalse($copy->published());
        $this->assertNull($copy->handle());
        $this->assertSame('about', $this->pages->findById($page->id())?->handle());
        $this->assertSame($page->parent()?->id(), $copy->parent()?->id());
        $this->assertSame('about', $page->handle());
    }

    public function test_the_copy_has_the_slugs_it_is_given_in_its_slug_columns()
    {
        $page = $this->original();

        $copy = $this->pages->duplicateEntity($page->id(), ['slug' => ['fr' => 'a-propos-copy', 'en' => 'about-copy']]);

        $this->assertSame('a-propos-copy', $copy->slug('fr'));
        $this->assertSame('about-copy', $copy->slug('en'));
        $this->assertSame(['a-propos-copy', 'about-copy'], array_values((array) DB::table('pages')->where('id', $copy->id())->first(['slug_fr', 'slug_en'])));
        $this->assertSame('a-propos', $this->pages->findById($page->id())?->slug('fr'));
        $this->assertSame($copy->id(), $this->pages->findBySlug('a-propos-copy', 'fr')?->id());
    }

    public function test_the_copy_of_the_home_page_gets_slugs()
    {
        $home = $this->pages->create(['handle' => 'home', 'title' => ['fr' => 'Accueil']]);

        $copy = $this->pages->duplicateEntity($home->id(), ['slug' => ['fr' => 'accueil-copy']]);

        $this->assertNull($copy->handle());
        $this->assertSame('accueil-copy', $copy->slug('fr'));
    }

    public function test_the_hooks_get_the_copy_before_and_after_it_is_saved()
    {
        $page = $this->original();
        $calls = [];

        $copy = $this->pages->duplicateEntity(
            $page->id(),
            [],
            [],
            function (Entity $copy) use (&$calls): void {
                $this->assertInstanceOf(Page::class, $copy);
                $calls[] = ['before', $copy->getModel()->exists];
            },
            function (Entity $copy) use (&$calls): void {
                $this->assertInstanceOf(Page::class, $copy);
                $calls[] = ['after', $copy->getModel()->exists, count($this->mediaRows($copy->id()))];
            },
        );

        $this->assertSame([['before', false], ['after', true, 3]], $calls);
        $this->assertNotSame($page->id(), $copy->id());
    }

    public function test_a_failure_writes_nothing()
    {
        $page = $this->original();
        $pages = PageModel::count();
        $rows = DB::table((new PageModel)->medias()->getTable())->count();

        foreach (['before', 'after'] as $hook) {
            $fail = function () use ($hook): void {
                throw new RuntimeException('The '.$hook.' hook failed.');
            };
            try {
                $this->pages->duplicateEntity($page->id(), [], ['medias'], $hook === 'before' ? $fail : null, $hook === 'after' ? $fail : null);
                $this->fail('The duplicate should have failed.');
            } catch (RuntimeException $e) {
                $this->assertSame('The '.$hook.' hook failed.', $e->getMessage());
            }

            $this->assertSame($pages, PageModel::withTrashed()->count(), $hook);
            $this->assertSame($rows, DB::table((new PageModel)->medias()->getTable())->count(), $hook);
        }
    }

    public function test_an_entity_out_of_the_query_context_is_not_found()
    {
        $page = $this->original();

        $this->expectException(ModelNotFoundException::class);

        $this->pages->withGlobalQuery(['type' => 'article'])->duplicateEntity($page->id());
    }

    public function test_only_the_relations_it_can_copy_are_accepted()
    {
        $this->pages->checkDuplicatedRelations(['medias', 'children', 'parent']);

        foreach (['unknown' => 'doesn\'t have as a relation', 'parent.medias' => 'only the children of a HasOne or a HasMany', 'jsonDataSchema' => 'doesn\'t have as a relation'] as $relation => $message) {
            try {
                $this->pages->checkDuplicatedRelations([$relation]);
                $this->fail($relation.' should have been refused.');
            } catch (LogicException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_children_are_copied_with_their_relations()
    {
        $page = $this->pages->create(['handle' => 'section', 'title' => ['fr' => 'Section']]);
        // A child whose parent is only its column: a child whose data refers to its parent
        // would be moved back to it by the sync of the reference
        $child = new PageModel;
        $child->forceFill(['parent_id' => $page->id(), 'slug_fr' => 'enfant'])->save();
        $child->attachMedia($this->media('child'), 'gallery');

        $copy = $this->pages->duplicateEntity($page->id(), ['slug' => ['fr' => 'section-copy']], ['children.medias']);

        $children = PageModel::where('parent_id', $copy->id())->get();
        $this->assertCount(1, $children);
        $this->assertNotSame($child->getKey(), $children[0]->getKey());
        $this->assertSame($this->mediaRows((string) $child->getKey()), $this->mediaRows((string) $children[0]->getKey()));
        $this->assertCount(1, $this->mediaRows((string) $child->getKey()));
        $this->assertSame(1, PageModel::where('parent_id', $page->id())->count());
    }
}
