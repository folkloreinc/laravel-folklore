<?php

namespace Folklore\Tests\Feature\Upgrade;

use Folklore\Eloquent\MediaUsagesSync;
use Folklore\Models\Page;
use Folklore\Tests\Feature\Pages\BlocksPerModelTestCase;
use Folklore\Tests\Feature\Pages\Fixtures\Article;
use Folklore\Tests\Feature\Pages\Fixtures\ColumnsBlock;
use Folklore\Tests\Feature\Pages\Fixtures\ConnectedPage;
use Folklore\Tests\Feature\Pages\Fixtures\FailingArticle;
use Folklore\Tests\Feature\Pages\Fixtures\LegacyRelationArticle;
use Folklore\Tests\Feature\Pages\Fixtures\Project;
use Folklore\Tests\Feature\Pages\Fixtures\Story;
use Folklore\Tests\Feature\Pages\Fixtures\UncastArticle;
use Folklore\Upgrade\Checks\BlocksCheck;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\Severity;
use Folklore\Upgrade\SharedBlocks;
use Folklore\Upgrade\Site;
use Folklore\Upgrade\Upgrade;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The cases where the conversion of blocks could lose or damage data without saying so, or
 * where `--check` would say the tables can be dropped too soon (docs/decisions/0026).
 */
class BlocksConversionEdgeCasesTest extends BlocksPerModelTestCase
{
    protected function tearDown(): void
    {
        FailingArticle::$fails = false;
        ConnectedPage::$connectionName = null;

        parent::tearDown();
    }

    /**
     * @param  list<class-string>  $models
     */
    private function siteWith(array $models): Site
    {
        return new Site(base_path(), $this->app['config'], $this->app['db'], models: $models);
    }

    /**
     * @return list<Finding>
     */
    private function check(?Site $site = null): array
    {
        return array_values([...(new BlocksCheck)->check($site ?? $this->site())]);
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function finding(array $findings, string $message): Finding
    {
        foreach ($findings as $finding) {
            if (str_contains($finding->message, $message)) {
                return $finding;
            }
        }
        $this->fail("No finding [{$message}] in:\n".implode("\n", array_map(fn (Finding $finding) => $finding->message, $findings)));
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function hasFinding(array $findings, string $message): bool
    {
        return count(array_filter($findings, fn (Finding $finding) => str_contains($finding->message, $message))) > 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function data(string $table, int $id): array
    {
        $data = json_decode((string) DB::table($table)->where('id', $id)->value('data'), true);

        return is_array($data) ? $data : [];
    }

    public function test_a_model_whose_blocks_are_not_cast_with_json_data_cast_is_not_converted_and_is_reported()
    {
        $media = $this->makeMedia();
        $quote = $this->block('quote', ['quote' => 'Uncast', 'image' => 'medias://'.$media->id]);
        $id = DB::table('block_articles')->insertGetId(['data' => json_encode(['blocks' => ['block://'.$quote]])]);
        DB::table('blocks_pivot')->insert(['block_id' => $quote, 'blockable_type' => UncastArticle::class, 'blockable_id' => $id]);
        $site = $this->siteWith([UncastArticle::class]);

        (new Upgrade)->convertBlocks($site, true);

        // Its blocks stay rows, rather than be converted without their media
        $this->assertSame(['block://'.$quote], $this->data('block_articles', $id)['blocks']);
        $finding = $this->finding($this->check($site), 'not cast with `JsonDataCast`');
        $this->assertSame(Severity::Todo, $finding->severity);
        $this->assertSame([UncastArticle::class.'::$data'], $finding->locations);
    }

    public function test_a_record_with_a_block_whose_data_cant_be_read_is_not_converted()
    {
        $truncated = DB::table('blocks')->insertGetId(['type' => 'quote', 'data' => '{"quote": "Trunc']);
        $twice = DB::table('blocks')->insertGetId(['type' => 'quote', 'data' => json_encode(json_encode(['quote' => 'Twice']))]);
        $fine = $this->block('quote', ['quote' => 'Fine']);
        $empty = DB::table('blocks')->insertGetId(['type' => 'quote', 'data' => null]);
        $broken = DB::table('block_articles')->insertGetId(['data' => json_encode(['blocks' => ['block://'.$fine, 'block://'.$truncated]])]);
        $decoded = DB::table('block_articles')->insertGetId(['data' => json_encode(['blocks' => ['block://'.$twice, 'block://'.$empty]])]);

        $conversion = (new Upgrade)->convertBlocks($this->site(), false);
        $this->assertSame([$truncated], $conversion?->unreadable);
        $this->assertSame(1, $conversion?->of(Article::class)?->records);
        $this->assertSame(Severity::Todo, $this->finding((new Upgrade)->plan($this->site())->notes, 'can\'t be read')->severity);

        (new Upgrade)->convertBlocks($this->site(), true);

        $this->assertSame(['block://'.$fine, 'block://'.$truncated], $this->data('block_articles', $broken)['blocks']);
        $this->assertSame([
            ['id' => (string) $twice, 'type' => 'quote', 'quote' => 'Twice'],
            ['id' => (string) $empty, 'type' => 'quote'],
        ], $this->data('block_articles', $decoded)['blocks']);
        $findings = $this->check();
        $this->assertSame(['block://'.$truncated], $this->finding($findings, 'rows of `blocks` have data that can\'t be read')->locations);
        $this->assertFalse($this->hasFinding($findings, 'can be dropped'));
    }

    public function test_blocks_under_another_key_than_blocks_are_converted_and_checked()
    {
        config(['site.blocks.types.columns' => ColumnsBlock::class]);
        $quote = $this->block('quote', ['quote' => 'In a column']);
        $columns = $this->block('columns', ['columns' => [['width' => 1, 'items' => ['blocks://'.$quote]]]]);
        $page = DB::table('pages')->insertGetId(['handle' => 'columns', 'data' => json_encode(['blocks' => ['blocks://'.$columns]])]);

        $this->assertSame(2, (new Upgrade)->convertBlocks($this->site(), false)?->of(Page::class)?->blocks());
        $this->assertContains('Folklore\\Models\\Page data.blocks: 2 levels (schema: 3)', $this->finding($this->check(), 'deepest nesting')->locations);
        // The quote is a block of the columns, not an orphan
        $this->assertFalse($this->hasFinding($this->check(), 'have no row in `blocks_pivot`'));

        (new Upgrade)->convertBlocks($this->site(), true);

        $this->assertSame(
            [['id' => (string) $quote, 'type' => 'quote', 'quote' => 'In a column']],
            $this->data('pages', $page)['blocks'][0]['columns'][0]['items'],
        );
        $this->assertTrue($this->hasFinding($this->check(), 'can be dropped'));
    }

    public function test_a_reference_at_a_key_that_no_schema_declares_keeps_the_tables()
    {
        $quote = $this->block('quote', ['quote' => 'Aside']);
        $text = $this->block('text', ['body' => 'Text', 'aside' => 'block://'.$quote]);
        $page = DB::table('pages')->insertGetId(['handle' => 'aside', 'data' => json_encode(['blocks' => ['blocks://'.$text]])]);

        $this->assertSame(['text block data: 1 references'], $this->finding($this->check(), 'outside the paths')->locations);

        (new Upgrade)->convertBlocks($this->site(), true);

        $this->assertSame('block://'.$quote, $this->data('pages', $page)['blocks'][0]['aside']);
        $findings = $this->check();
        $this->assertSame(['Folklore\\Models\\Page data: 1 references'], $this->finding($findings, 'outside the paths')->locations);
        $this->assertFalse($this->hasFinding($findings, 'can be dropped'));
    }

    public function test_the_json_of_a_record_is_written_with_its_relations_or_not_at_all()
    {
        $ids = $this->legacySite();
        FailingArticle::$fails = true;

        try {
            (new Upgrade)->convertBlocks($this->siteWith([FailingArticle::class, Project::class]), true);
            $this->fail('The media were synced.');
        } catch (RuntimeException $e) {
            $this->assertSame('The media could not be synced.', $e->getMessage());
        }

        $this->assertSame('block://'.$ids['blocks']['stack'], $this->data('block_articles', $ids['article'])['blocks'][0]);
    }

    public function test_a_converted_record_whose_relations_are_not_synced_is_synced_again()
    {
        $ids = $this->legacySite();
        (new Upgrade)->convertBlocks($this->site(), true);
        // As when the process stopped between the write of the JSON and the sync
        $article = Article::withTrashed()->findOrFail($ids['article']);
        $article->medias()->detach();

        $again = (new Upgrade)->convertBlocks($this->site(), false);
        $this->assertSame(0, $again?->records());
        $this->assertSame(1, $again?->of(Article::class)?->relations);
        $this->assertFalse($again?->isEmpty());
        $this->artisan('folklore:upgrade', ['--dry-run' => true, '--model' => self::MODELS])
            ->expectsOutputToContain('Would sync the relations of 1 records of `'.Article::class.'`')
            ->assertSuccessful();

        $this->artisan('folklore:upgrade', ['--force' => true, '--model' => self::MODELS])->assertSuccessful();

        $this->assertSame([$ids['media']], $article->medias(MediaUsagesSync::HANDLE)->pluck('id')->all());
        $this->assertTrue((new Upgrade)->convertBlocks($this->site(), false)?->isEmpty());
    }

    public function test_a_block_already_converted_into_a_record_is_shared_with_a_reference_to_it()
    {
        $quote = $this->block('quote', ['quote' => 'Converted']);
        $page = DB::table('pages')->insertGetId(['handle' => 'converted', 'data' => json_encode(['blocks' => [['id' => (string) $quote, 'type' => 'quote', 'quote' => 'Converted']]])]);
        $project = DB::table('block_projects')->insertGetId(['data' => json_encode(['sections' => [['blocks' => ['blocks://'.$quote]]]])]);

        $this->assertSame([$quote => 2], (new Upgrade)->convertBlocks($this->site(), false)?->shared);
        $this->assertSame(
            ["block://{$quote}: Page#{$page} data.blocks (converted), Project#{$project} data.sections.0.blocks"],
            $this->finding($this->check(), 'referenced more than once')->locations,
        );
        try {
            (new Upgrade)->convertBlocks($this->site(), true);
            $this->fail('The shared block was copied.');
        } catch (SharedBlocks) {
            $this->assertSame('blocks://'.$quote, $this->data('block_projects', $project)['sections'][0]['blocks'][0]);
        }

        // Once copied, the copies are no longer reported
        (new Upgrade)->convertBlocks($this->site(), true, copyShared: true);
        $this->assertSame([], (new Upgrade)->convertBlocks($this->site(), false)?->shared);
        $this->assertFalse($this->hasFinding($this->check(), 'referenced more than once'));
    }

    public function test_the_orphans_and_the_other_tables_are_reported_once_the_blocks_are_converted()
    {
        $ids = $this->legacySite();
        DB::table('blocks_pivot')->where('blockable_type', 'App\\Models\\Other')->delete();
        (new Upgrade)->convertBlocks($this->site(), true);
        $orphan = $this->block('quote', ['quote' => 'Orphan']);

        $findings = $this->check();
        $this->assertTrue($this->hasFinding($findings, 'can be dropped'));
        $this->assertContains('block://'.$orphan, $this->finding($findings, 'have no row in `blocks_pivot`')->locations);

        Schema::create('block_tags', function (Blueprint $table) {
            $table->id();
            $table->morphs('taggable');
        });
        DB::table('block_tags')->insert(['taggable_type' => 'Folklore\\Models\\Block', 'taggable_id' => $ids['blocks']['text']]);

        $findings = $this->check();
        $this->assertFalse($this->hasFinding($findings, 'can be dropped'));
        $this->assertSame(['block_tags.taggable_type: 1 rows'], $this->finding($findings, 'Other tables link rows to blocks')->locations);
    }

    public function test_a_reference_in_another_json_attribute_of_a_model_with_blocks_keeps_the_tables()
    {
        Schema::create('block_stories', function (Blueprint $table) {
            $table->id();
            $table->longText('data')->nullable();
            $table->longText('meta')->nullable();
            $table->timestamps();
        });
        $quote = $this->block('quote', ['quote' => 'Related']);
        DB::table('block_stories')->insert(['data' => json_encode(['blocks' => []]), 'meta' => json_encode(['related' => 'block://'.$quote])]);

        $findings = $this->check($this->siteWith([Story::class]));

        $this->assertSame([Story::class.' meta: 1 references'], $this->finding($findings, 'outside the paths')->locations);
        $this->assertFalse($this->hasFinding($findings, 'can be dropped'));
    }

    public function test_a_1x_relation_to_the_blocks_doesnt_detach_the_rows_of_blocks_pivot()
    {
        $quote = $this->block('quote', ['quote' => 'Quote']);
        $pivotOnly = $this->block('quote', ['quote' => 'Pivot only']);
        $id = DB::table('block_articles')->insertGetId(['data' => json_encode(['blocks' => ['block://'.$quote]])]);
        DB::table('blocks_pivot')->insert([
            ['block_id' => $quote, 'blockable_type' => LegacyRelationArticle::class, 'blockable_id' => $id],
            ['block_id' => $pivotOnly, 'blockable_type' => LegacyRelationArticle::class, 'blockable_id' => $id],
        ]);

        (new Upgrade)->convertBlocks($this->siteWith([LegacyRelationArticle::class]), true);

        $this->assertSame((string) $quote, $this->data('block_articles', $id)['blocks'][0]['id']);
        $this->assertSame(2, DB::table('blocks_pivot')->where('blockable_type', LegacyRelationArticle::class)->count());
    }

    public function test_empty_objects_stay_objects()
    {
        $quote = $this->block('quote', ['quote' => 'Quote', 'style' => new \stdClass]);
        $id = DB::table('block_articles')->insertGetId(['data' => '{"title":"Empty","meta":{},"blocks":["block://'.$quote.'"]}']);

        (new Upgrade)->convertBlocks($this->site(), true);

        $raw = (string) DB::table('block_articles')->where('id', $id)->value('data');
        $this->assertStringContainsString('"meta":{}', $raw);
        $this->assertStringContainsString('"style":{}', $raw);
    }

    public function test_an_id_type_or_handle_of_a_blocks_data_that_differs_from_its_row_is_reported_and_kept()
    {
        $video = $this->block('video', ['id' => 'dQw4w9WgXcQ', 'url' => 'https://example.com/video']);
        $handled = $this->block('quote', ['handle' => 'intro', 'legacy_handle' => 'taken', 'quote' => 'Handled'], 'main');
        $same = $this->block('quote', ['handle' => 'same', 'type' => 'quote', 'quote' => 'Same'], 'same');
        DB::table('blocks')->where('id', $same)->update(['data' => json_encode(['id' => $same, 'handle' => 'same', 'type' => 'quote', 'quote' => 'Same'])]);
        $id = DB::table('block_articles')->insertGetId(['data' => json_encode(['blocks' => ['block://'.$video, 'block://'.$handled, 'block://'.$same]])]);

        $conflicts = [$video => ['id' => 'legacy_id'], $handled => ['handle' => 'legacy_handle_2']];
        $locations = ["block://{$video}: id → legacy_id", "block://{$handled}: handle → legacy_handle_2"];
        $this->assertSame($conflicts, (new Upgrade)->convertBlocks($this->site(), false)?->conflicts);
        $note = $this->finding((new Upgrade)->plan($this->site())->notes, 'differs from the row\'s');
        $this->assertSame(Severity::Todo, $note->severity);
        $this->assertSame($locations, $note->locations);
        $finding = $this->finding($this->check(), 'differs from the row\'s');
        $this->assertSame(Severity::Todo, $finding->severity);
        $this->assertSame($locations, $finding->locations);

        (new Upgrade)->convertBlocks($this->site(), true);

        $this->assertSame([
            ['id' => (string) $video, 'type' => 'video', 'url' => 'https://example.com/video', 'legacy_id' => 'dQw4w9WgXcQ'],
            ['id' => (string) $handled, 'type' => 'quote', 'handle' => 'main', 'legacy_handle' => 'taken', 'quote' => 'Handled', 'legacy_handle_2' => 'intro'],
            ['id' => (string) $same, 'type' => 'quote', 'handle' => 'same', 'quote' => 'Same'],
        ], $this->data('block_articles', $id)['blocks']);
        // Once converted, the rows are not read again
        $this->assertFalse($this->hasFinding($this->check(), 'differs from the row\'s'));
        $this->assertSame([], (new Upgrade)->convertBlocks($this->site(), false)?->conflicts);
    }

    public function test_only_the_blocks_that_the_conversion_reaches_are_reported_for_their_id_type_or_handle()
    {
        $reached = $this->block('video', ['id' => 'reached']);
        // An orphan: no row in `blocks_pivot`, no reference
        $this->block('video', ['id' => 'orphan']);
        $unread = $this->block('video', ['id' => 'unread']);
        DB::table('block_articles')->insert(['data' => json_encode(['blocks' => ['block://'.$reached]])]);
        // A block that only `blocks_pivot` links, to an owner whose JSON the conversion doesn't read
        DB::table('blocks_pivot')->insert(['block_id' => $unread, 'blockable_type' => 'App\\Models\\Other', 'blockable_id' => 1]);

        $finding = $this->finding($this->check(), 'differs from the row\'s');
        $this->assertSame(["block://{$reached}: id → legacy_id"], $finding->locations);
        $this->assertStringStartsWith('1 rows of `blocks`', $finding->message);

        $this->assertSame([$reached => ['id' => 'legacy_id']], (new Upgrade)->convertBlocks($this->site(), false)?->conflicts);

        // Once it is converted, the orphan's and the other owner's data leave no finding
        (new Upgrade)->convertBlocks($this->site(), true);
        $this->assertFalse($this->hasFinding($this->check(), 'differs from the row\'s'));
    }

    public function test_the_values_that_an_earlier_conversion_replaced_are_reported_until_they_are_restored()
    {
        $video = $this->block('video', ['id' => 'dQw4w9WgXcQ', 'url' => 'https://example.com/video']);
        $same = $this->block('quote', ['quote' => 'Same']);
        // Converted by an alpha that set the id from the row, and dropped the data's own
        $object = ['id' => (string) $video, 'type' => 'video', 'url' => 'https://example.com/video'];
        $id = DB::table('block_articles')->insertGetId(['data' => json_encode(['blocks' => [$object, ['id' => (string) $same, 'type' => 'quote', 'quote' => 'Same']]])]);

        $finding = $this->finding($this->check(), 'converted by an earlier alpha lost');
        $this->assertSame(Severity::Todo, $finding->severity);
        $this->assertSame(["block://{$video}: id → legacy_id"], $finding->locations);

        // Restored under the key the conversion keeps it under
        DB::table('block_articles')->where('id', $id)->update(['data' => json_encode(['blocks' => [[...$object, 'legacy_id' => 'dQw4w9WgXcQ']]])]);
        $this->assertFalse($this->hasFinding($this->check(), 'converted by an earlier alpha lost'));
    }

    public function test_a_reference_to_a_parent_block_is_counted_apart()
    {
        $stack = $this->block('stack');
        DB::table('blocks')->where('id', $stack)->update(['data' => json_encode(['blocks' => ['blocks://'.$stack]])]);
        DB::table('pages')->insert(['handle' => 'loop', 'data' => json_encode(['blocks' => ['blocks://'.$stack]])]);

        $conversion = (new Upgrade)->convertBlocks($this->site(), false);

        $this->assertSame(['data.blocks' => ['blocks' => 1, 'missing' => 0, 'circular' => 1]], $conversion?->of(Page::class)?->paths);
        $this->assertSame(0, $conversion?->missing);
        $this->assertSame(1, $conversion?->circular);
        $this->assertSame(['block://'.$stack.' blocks → block://'.$stack], $this->finding($this->check(), 'refer to one of their own parents')->locations);
    }

    public function test_a_row_of_blocks_pivot_whose_owner_is_deleted_for_good_doesnt_keep_the_tables()
    {
        $this->legacySite();
        DB::table('blocks_pivot')->where('blockable_type', 'App\\Models\\Other')->delete();
        (new Upgrade)->convertBlocks($this->site(), true);
        $lost = $this->block('quote', ['quote' => 'Of a deleted article']);
        DB::table('blocks_pivot')->insert(['block_id' => $lost, 'blockable_type' => Article::class, 'blockable_id' => 999]);

        $findings = $this->check();

        $this->assertTrue($this->hasFinding($findings, 'can be dropped'));
        $this->assertSame([Article::class.': 1 owners that don\'t exist'], $this->finding($findings, 'link an owner or a block that doesn\'t exist')->locations);
    }

    public function test_the_check_reads_the_blocks_on_the_connection_of_the_models_that_hold_them()
    {
        $this->legacySite();
        // The pages, with the blocks, are on the connection that was the default one
        ConnectedPage::$connectionName = (string) config('database.default');
        config([
            'site.pages.model' => ConnectedPage::class,
            'database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'other',
        ]);

        $this->assertTrue($this->hasFinding($this->check(), '`blocks_pivot` links 6 blocks'));
        $this->assertSame(1, (new Upgrade)->convertBlocks($this->site(), false)?->of(ConnectedPage::class)?->blocks());
    }
}
