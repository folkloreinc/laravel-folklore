<?php

namespace Folklore\Tests\Feature\Upgrade;

use Folklore\Eloquent\MediaUsagesSync;
use Folklore\Models\Page;
use Folklore\Tests\Feature\Pages\BlocksPerModelTestCase;
use Folklore\Tests\Feature\Pages\Fixtures\Article;
use Folklore\Tests\Feature\Pages\Fixtures\BrokenSchema;
use Folklore\Tests\Feature\Pages\Fixtures\Project;
use Folklore\Tests\Feature\Pages\Fixtures\QuoteBlock;
use Folklore\Upgrade\SharedBlocks;
use Folklore\Upgrade\Upgrade;
use Illuminate\Support\Facades\DB;

/**
 * `folklore:upgrade` converts the blocks of models other than pages, at the paths their schema
 * declares with `Json::blocks()`, two levels deep (docs/decisions/0026).
 */
class BlocksPerModelConversionTest extends BlocksPerModelTestCase
{
    public function test_the_dry_run_counts_by_model_and_by_path_and_writes_nothing()
    {
        $ids = $this->legacySite();
        $before = DB::table('block_articles')->value('data');

        $conversion = (new Upgrade)->convertBlocks($this->site(), false);

        $this->assertNotNull($conversion);
        $this->assertSame(1, $conversion->pages);
        $this->assertSame(5, $conversion->blocks);
        $this->assertSame(1, $conversion->missing);
        $this->assertSame(3, $conversion->records());
        $this->assertSame(['data.blocks' => ['blocks' => 1, 'missing' => 0, 'circular' => 0]], $conversion->of(Page::class)?->paths);
        $this->assertSame([
            'data.blocks' => ['blocks' => 2, 'missing' => 0, 'circular' => 0],
            'data.sections.*.blocks' => ['blocks' => 1, 'missing' => 0, 'circular' => 0],
        ], $conversion->of(Article::class)?->paths);
        $this->assertSame(1, $conversion->of(Article::class)?->records);
        $this->assertSame(['data.sections.*.blocks' => ['blocks' => 1, 'missing' => 1, 'circular' => 0]], $conversion->of(Project::class)?->paths);
        $this->assertSame(['App\\Models\\Other' => 1], $conversion->leftByOwner);
        $this->assertSame([], $conversion->shared);
        $this->assertSame($before, DB::table('block_articles')->value('data'));
    }

    public function test_the_blocks_of_other_models_are_put_into_their_records_with_their_media()
    {
        $ids = $this->legacySite();
        $blocks = $ids['blocks'];

        (new Upgrade)->convertBlocks($this->site(), true);

        $article = json_decode((string) DB::table('block_articles')->value('data'), true);
        $this->assertSame([
            ['id' => (string) $blocks['stack'], 'type' => 'stack', 'blocks' => [
                ['id' => (string) $blocks['nested'], 'type' => 'quote', 'quote' => 'Nested', 'image' => 'medias://'.$ids['media']],
            ]],
        ], $article['blocks']);
        $this->assertSame([['id' => (string) $blocks['section'], 'type' => 'quote', 'handle' => 'intro', 'quote' => 'Section']], $article['sections'][0]['blocks']);

        $project = json_decode((string) DB::table('block_projects')->value('data'), true);
        $this->assertSame(['title' => 'No blocks'], $project['sections'][0]);
        $this->assertSame([['id' => (string) $blocks['project'], 'type' => 'quote', 'quote' => 'Project']], $project['sections'][1]['blocks']);

        // The deleted article has its blocks, their media, and reads them typed
        $model = Article::withTrashed()->findOrFail($ids['article']);
        $this->assertSame([$ids['media']], $model->medias(MediaUsagesSync::HANDLE)->pluck('id')->all());
        $nested = $model->toEntity()->blocks()[0]->blocks()[0];
        $this->assertInstanceOf(QuoteBlock::class, $nested);
        $this->assertSame('Nested', $nested->quote());
    }

    public function test_it_has_nothing_left_to_convert_after_and_the_converted_rows_stay_covered()
    {
        $this->legacySite();
        (new Upgrade)->convertBlocks($this->site(), true);

        $again = (new Upgrade)->convertBlocks($this->site(), false);

        $this->assertNotNull($again);
        $this->assertTrue($again->isEmpty());
        $this->assertSame(['App\\Models\\Other' => 1], $again->leftByOwner);
    }

    public function test_a_block_referenced_twice_is_not_copied_unless_asked()
    {
        $ids = $this->legacySite();
        DB::table('block_projects')->insert(['data' => json_encode(['sections' => [['blocks' => ['blocks://'.$ids['blocks']['section']]]]])]);
        $before = DB::table('block_articles')->value('data');

        $conversion = (new Upgrade)->convertBlocks($this->site(), false);
        $this->assertSame([$ids['blocks']['section'] => 2], $conversion?->shared);

        try {
            (new Upgrade)->convertBlocks($this->site(), true);
            $this->fail('The shared block was copied.');
        } catch (SharedBlocks $e) {
            $this->assertStringContainsString('block://'.$ids['blocks']['section'], $e->getMessage());
        }
        $this->assertSame($before, DB::table('block_articles')->value('data'));

        (new Upgrade)->convertBlocks($this->site(), true, copyShared: true);
        $copies = DB::table('block_projects')->orderByDesc('id')->value('data');
        $this->assertSame((string) $ids['blocks']['section'], json_decode((string) $copies, true)['sections'][0]['blocks'][0]['id']);
    }

    public function test_the_command_converts_every_model_and_refuses_shared_blocks()
    {
        $ids = $this->legacySite();

        $this->artisan('folklore:upgrade', ['--dry-run' => true, '--model' => self::MODELS])
            ->expectsOutputToContain('Would convert the data of 1 records of `'.Article::class.'`: 3 blocks of `blocks` put into their record, at every level.')
            ->expectsOutputToContain('data.sections.*.blocks: 1 blocks, 1 missing')
            ->expectsOutputToContain('1 rows of `blocks_pivot` of `App\\Models\\Other` stay.')
            ->assertSuccessful();

        DB::table('block_projects')->insert(['data' => json_encode(['sections' => [['blocks' => ['blocks://'.$ids['blocks']['project']]]]])]);
        $this->artisan('folklore:upgrade', ['--force' => true, '--model' => self::MODELS])
            ->expectsOutputToContain('The blocks were not converted')
            ->assertFailed();
        $this->assertSame('block://'.$ids['blocks']['stack'], json_decode((string) DB::table('block_articles')->value('data'), true)['blocks'][0]);

        $this->artisan('folklore:upgrade', ['--force' => true, '--copy-shared-blocks' => true, '--model' => self::MODELS])
            ->expectsOutputToContain('Converted the data of 2 records of `'.Project::class.'`: 2 blocks put into their record.')
            ->assertSuccessful();
        $this->assertSame((string) $ids['blocks']['stack'], json_decode((string) DB::table('block_articles')->value('data'), true)['blocks'][0]['id']);
    }

    public function test_a_schema_that_cant_be_read_stops_the_upgrade_before_it_writes()
    {
        $ids = $this->legacySite();

        $this->artisan('folklore:upgrade', ['--force' => true, '--model' => [...self::MODELS, BrokenSchema::class]])
            ->expectsOutputToContain('Nothing was upgraded')
            ->assertFailed();
        $this->assertSame('block://'.$ids['blocks']['stack'], json_decode((string) DB::table('block_articles')->value('data'), true)['blocks'][0]);
    }
}
