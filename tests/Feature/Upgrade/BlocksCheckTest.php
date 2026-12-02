<?php

namespace Folklore\Tests\Feature\Upgrade;

use Folklore\Tests\Feature\Pages\BlocksPerModelTestCase;
use Folklore\Tests\Feature\Pages\Fixtures\Article;
use Folklore\Tests\Feature\Pages\Fixtures\BrokenSchema;
use Folklore\Tests\Feature\Pages\Fixtures\Project;
use Folklore\Tests\Feature\Pages\Fixtures\TextBlock;
use Folklore\Tests\Feature\Upgrade\Fixtures\SiteBlock;
use Folklore\Upgrade\Checks\BlocksCheck;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\Severity;
use Folklore\Upgrade\Site;
use Folklore\Upgrade\Upgrade;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `folklore:upgrade --check` details the blocks of a 1.1 site (docs/decisions/0026): the rows
 * of `blocks_pivot` by owner type, the references outside the converted paths, the broken
 * references, the shared blocks, the depth, the types and the other tables linked to blocks.
 */
class BlocksCheckTest extends BlocksPerModelTestCase
{
    /**
     * @return list<Finding>
     */
    private function check(): array
    {
        return array_values([...(new BlocksCheck)->check($this->site())]);
    }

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

    public function test_it_details_blocks_pivot_by_owner_type()
    {
        $this->legacySite();

        $findings = $this->check();

        $pivot = $this->finding($findings, '`blocks_pivot` links 6 blocks to 5 owner types');
        $this->assertSame(Severity::Todo, $pivot->severity);
        $this->assertSame([
            'App\\Models\\Other: 1 rows, 1 owners (NOT converted: the model declares no blocks)',
            'Folklore\\Models\\Block: 1 rows, 1 owners (nested blocks, converted with their owner)',
            'Folklore\\Models\\Page: 1 rows, 1 owners (converted)',
            Article::class.': 2 rows, 1 owners (converted)',
            Project::class.': 1 rows, 1 owners (converted)',
        ], $pivot->locations);
        $this->assertSame(['App\\Models\\Other'], $this->finding($findings, 'belong to models that declare no blocks')->locations);
        $this->assertStringContainsString('Keep `blocks` and `blocks_pivot`', (string) $pivot->fix);
        $this->assertFalse($this->hasFinding($findings, 'can be dropped'));
    }

    public function test_it_reports_orphans_and_broken_references()
    {
        $ids = $this->legacySite();
        $orphan = $this->block('quote', ['quote' => 'Orphan']);
        DB::table('blocks_pivot')->insert([
            ['block_id' => $ids['blocks']['project'], 'blockable_type' => Article::class, 'blockable_id' => 999],
            ['block_id' => 998, 'blockable_type' => Project::class, 'blockable_id' => $ids['project']],
        ]);

        $findings = $this->check();

        $this->assertSame(['block://'.$orphan], $this->finding($findings, 'have no row in `blocks_pivot` and no reference')->locations);
        $this->assertSame(['Project#'.$ids['project'].' data.sections.1.blocks → block://999'], $this->finding($findings, 'references to rows of `blocks` that don\'t exist')->locations);
        $this->assertSame([
            'App\\Models\\Other: not a model',
            Article::class.': 1 owners that don\'t exist',
            Project::class.': 1 rows to blocks that don\'t exist',
        ], $this->finding($findings, 'link an owner or a block that doesn\'t exist')->locations);
    }

    public function test_it_reports_the_blocks_shared_by_the_references_and_by_the_pivot()
    {
        $ids = $this->legacySite();
        DB::table('block_projects')->insert(['data' => json_encode(['sections' => [['blocks' => ['blocks://'.$ids['blocks']['section']]]]])]);
        DB::table('blocks_pivot')->insert(['block_id' => $ids['blocks']['text'], 'blockable_type' => Article::class, 'blockable_id' => $ids['article']]);

        $findings = $this->check();

        $references = $this->finding($findings, 'referenced more than once in the JSON');
        $this->assertSame(Severity::Breaking, $references->severity);
        $this->assertSame(['block://'.$ids['blocks']['section'].': Article#'.$ids['article'].' data.sections.0.blocks, Project#'.($ids['project'] + 1).' data.sections.0.blocks'], $references->locations);
        $this->assertStringContainsString('--copy-shared-blocks', (string) $references->fix);
        $pivot = $this->finding($findings, 'more than one owner in `blocks_pivot`, but not in the JSON');
        $this->assertSame(['block://'.$ids['blocks']['text'].': Folklore\\Models\\Page#'.$ids['page'].', '.Article::class.'#'.$ids['article']], $pivot->locations);
    }

    public function test_it_compares_the_depth_with_the_schema_and_lists_the_types()
    {
        $this->legacySite();
        config(['site.blocks.depth' => 1]);
        $gallery = $this->block('gallery', ['images' => [], 'caption' => 'A']);
        $text = $this->block('text', ['body' => 'Nested']);
        $stack = $this->block('stack', ['blocks' => ['blocks://'.$text, 'blocks://'.$gallery]]);
        DB::table('pages')->insert(['handle' => 'deep', 'data' => json_encode(['blocks' => ['blocks://'.$stack]])]);

        $findings = $this->check();

        $this->assertSame([
            'Folklore\\Models\\Page data.blocks: 2 levels, deeper than the 1 of its schema',
            Article::class.' data.blocks: 2 levels, deeper than the 1 of its schema',
        ], $this->finding($findings, 'nested deeper than the depth of their list')->locations);
        // A stack is not offered at a depth of 1; the blocks of blocks may be of any of the site's types
        $this->assertSame([
            'gallery (1 blocks): Folklore\\Models\\Page data.blocks (nested)',
            'stack (2 blocks): Folklore\\Models\\Page data.blocks',
            'stack (2 blocks): '.Article::class.' data.blocks',
        ], $this->finding($findings, 'not offered by the list that holds them')->locations);
        $this->assertContains('gallery (1): caption, images', $this->finding($findings, 'keys stored in the data of each block type')->locations);
        $this->assertContains('quote (4): image, quote', $this->finding($findings, 'keys stored in the data of each block type')->locations);
    }

    public function test_it_reports_references_outside_the_converted_paths_and_other_tables_linked_to_blocks()
    {
        $ids = $this->legacySite();
        DB::table('block_articles')->insert(['data' => json_encode(['related' => ['block://'.$ids['blocks']['other']]])]);
        Schema::create('block_tags', function (Blueprint $table) {
            $table->id();
            $table->morphs('taggable');
        });
        DB::table('block_tags')->insert(['taggable_type' => 'Folklore\\Models\\Block', 'taggable_id' => $ids['blocks']['text']]);

        $findings = $this->check();

        $this->assertSame([Article::class.' data: 1 references'], $this->finding($findings, 'outside the paths that `folklore:upgrade` converts')->locations);
        $this->assertSame(['block_tags.taggable_type: 1 rows'], $this->finding($findings, 'Other tables link rows to blocks')->locations);
    }

    public function test_it_says_the_tables_can_be_dropped_only_once_every_model_is_converted()
    {
        $this->legacySite();
        DB::table('blocks_pivot')->where('blockable_type', 'App\\Models\\Other')->delete();
        $this->assertFalse($this->hasFinding($this->check(), 'can be dropped'));

        (new Upgrade)->convertBlocks($this->site(), true);

        $findings = $this->check();
        $this->assertSame(Severity::Info, $this->finding($findings, 'The blocks are converted')->severity);
        $this->assertTrue($this->hasFinding($findings, 'can be dropped'));
    }

    public function test_a_block_of_the_pivot_that_no_json_holds_keeps_the_tables()
    {
        $ids = $this->legacySite();
        DB::table('blocks_pivot')->where('blockable_type', 'App\\Models\\Other')->delete();
        (new Upgrade)->convertBlocks($this->site(), true);
        // A block linked to its project by the pivot only, as code that attached it would
        $only = $this->block('quote', ['quote' => 'Pivot only']);
        DB::table('blocks_pivot')->insert(['block_id' => $only, 'blockable_type' => Project::class, 'blockable_id' => $ids['project']]);

        $this->assertFalse($this->hasFinding($this->check(), 'can be dropped'));
    }

    /**
     * The table of `medias_pivot`, with the prefix of laravel-mediatheque 2.
     */
    private function mediasPivot(): string
    {
        return config('mediatheque.table_prefix', 'mediatheque_').'medias_pivot';
    }

    public function test_the_rows_of_a_removed_block_model_in_other_tables_keep_the_tables()
    {
        $ids = $this->legacySite();
        DB::table('blocks_pivot')->where('blockable_type', 'App\\Models\\Other')->delete();
        (new Upgrade)->convertBlocks($this->site(), true);
        $this->assertTrue($this->hasFinding($this->check(), 'can be dropped'));

        // The media of a block of the site's own block model, removed before the conversion,
        // and of a removed model whose rows link no row of `blocks`
        DB::table($this->mediasPivot())->insert([
            ['media_id' => $ids['media'], 'morphable_type' => 'App\\Models\\Block', 'morphable_id' => $ids['blocks']['text'], 'handle' => 'image', 'order' => 0],
            ['media_id' => $ids['media'], 'morphable_type' => 'App\\Models\\Gone', 'morphable_id' => 9999, 'handle' => 'image', 'order' => 0],
        ]);

        $findings = $this->check();

        $this->assertFalse($this->hasFinding($findings, 'can be dropped'));
        $unresolved = $this->finding($findings, 'through morph types that can\'t be resolved');
        $this->assertSame(Severity::Todo, $unresolved->severity);
        $this->assertSame([$this->mediasPivot().'.morphable_type App\\Models\\Block: 1 rows'], $unresolved->locations);
        $this->assertFalse($this->hasFinding($findings, 'Other tables link rows to blocks:'));
    }

    public function test_the_rows_of_a_subclass_of_the_block_model_in_other_tables_are_reported()
    {
        $ids = $this->legacySite();
        DB::table($this->mediasPivot())->insert([
            'media_id' => $ids['media'],
            'morphable_type' => SiteBlock::class,
            'morphable_id' => $ids['blocks']['text'],
            'handle' => 'image',
            'order' => 0,
        ]);

        $findings = $this->check();

        $this->assertSame([$this->mediasPivot().'.morphable_type: 1 rows'], $this->finding($findings, 'Other tables link rows to blocks')->locations);
        $this->assertFalse($this->hasFinding($findings, 'through morph types that can\'t be resolved'));
    }

    public function test_a_schema_that_cant_be_read_is_breaking()
    {
        $this->legacySite();
        $site = new Site(base_path(), $this->app['config'], $this->app['db'], models: [...self::MODELS, BrokenSchema::class]);

        $findings = array_values([...(new BlocksCheck)->check($site)]);

        $finding = $this->finding($findings, 'can\'t be read to find its blocks');
        $this->assertSame(Severity::Breaking, $finding->severity);
        $this->assertStringContainsString(BrokenSchema::class, $finding->message);
    }

    public function test_it_reports_the_deprecated_pages_blocks()
    {
        config(['site.blocks.types' => [], 'site.pages.blocks.types' => ['text' => TextBlock::class]]);
        $deprecated = $this->finding($this->check(), '`site.pages.blocks` is deprecated');
        $this->assertSame(Severity::Deprecated, $deprecated->severity);

        config(['site.blocks.types' => ['text' => TextBlock::class]]);
        $both = $this->finding($this->check(), '`site.pages.blocks` is ignored');
        $this->assertSame(Severity::Todo, $both->severity);
        $this->assertFalse($this->hasFinding($this->check(), 'is deprecated'));
    }
}
