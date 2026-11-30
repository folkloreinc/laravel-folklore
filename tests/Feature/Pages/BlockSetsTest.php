<?php

namespace Folklore\Tests\Feature\Pages;

use Folklore\Entities\Block;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\UnionType;
use Folklore\Models\Page;
use Folklore\Pages\BlockPaths;
use Folklore\Pages\BlockRegistry;
use Folklore\Pages\BlocksType;
use Folklore\Tests\Feature\Pages\Fixtures\Article;
use Folklore\Tests\Feature\Pages\Fixtures\Project;
use Folklore\Tests\Feature\Pages\Fixtures\QuoteBlock;
use Folklore\Tests\Feature\Pages\Fixtures\StackBlock;
use InvalidArgumentException;

/**
 * Named sets of block types (docs/decisions/0026): `site.blocks.sets`, beside the pages' set,
 * `Json::blocks()` in a model's schema, and the paths of a model's blocks.
 */
class BlockSetsTest extends BlocksPerModelTestCase
{
    public function test_each_set_has_its_types()
    {
        $this->assertSame(['text', 'stack'], array_keys(BlockRegistry::of()->types()));
        $this->assertSame(['quote', 'stack'], array_keys(BlockRegistry::of('articles')->types()));
        $this->assertSame(2, BlockRegistry::of('articles')->depth());
        $this->assertSame(BlockRegistry::PAGES, $this->app->make(BlockRegistry::class)->name());
        $this->assertSame(BlockRegistry::of('articles'), BlockRegistry::of('articles'));
        $this->assertSame(['pages', 'articles'], BlockRegistry::of()->sets());
    }

    public function test_a_set_that_is_not_declared_is_refused()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('site.blocks.sets');

        BlockRegistry::of('missing');
    }

    public function test_a_type_of_a_set_that_is_no_block_class_is_refused_with_its_key()
    {
        config(['site.blocks.sets.articles.types' => ['quote' => Article::class]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('site.blocks.sets.articles.types');

        BlockRegistry::of('articles')->types();
    }

    public function test_json_blocks_is_a_list_of_the_union_of_a_set()
    {
        $list = Json::blocks('articles');

        $this->assertInstanceOf(BlocksType::class, $list);
        $this->assertSame('articles', $list->set);
        $this->assertSame(2, $list->depth);
        $union = $list->getOf();
        $this->assertInstanceOf(UnionType::class, $union);
        $this->assertSame(['quote', 'stack'], array_keys($union->getVariants()));

        // The stack's own blocks are of the same set, and the deepest level has no stack
        $nested = $union->getVariant('stack')?->getProperty('blocks');
        $this->assertInstanceOf(BlocksType::class, $nested);
        $this->assertInstanceOf(UnionType::class, $nested->getOf());
        $this->assertSame(['quote'], array_keys($nested->getOf()->getVariants()));
    }

    public function test_json_blocks_takes_a_depth_and_defaults_to_the_pages_set()
    {
        $list = Json::blocks(depth: 1);

        $this->assertSame(BlockRegistry::PAGES, $list->set);
        $this->assertInstanceOf(UnionType::class, $list->getOf());
        $this->assertSame(['text'], array_keys($list->getOf()->getVariants()));
        $this->assertSame(['text', 'stack'], array_keys(Json::blocks()->getOf()->getVariants()));
    }

    public function test_the_blocks_of_a_block_are_read_with_the_types_of_its_set()
    {
        $blocks = BlockRegistry::of('articles')->toEntities([
            ['id' => '1', 'type' => 'stack', 'blocks' => [['id' => '2', 'type' => 'quote', 'quote' => 'Nested']]],
        ]);

        $stack = $blocks[0];
        $this->assertInstanceOf(StackBlock::class, $stack);
        $this->assertSame('articles', $stack->blockSet());
        $quote = $stack->blocks()[0];
        $this->assertInstanceOf(QuoteBlock::class, $quote);
        $this->assertSame('Nested', $quote->quote());

        // From the pages' set, `quote` is no type of it
        $page = BlockRegistry::of()->toEntities([['type' => 'stack', 'blocks' => [['type' => 'quote']]]]);
        $this->assertNotInstanceOf(QuoteBlock::class, $page[0]->blocks()[0]);
        $this->assertInstanceOf(Block::class, $page[0]->blocks()[0]);
    }

    public function test_the_paths_of_the_blocks_of_a_model_come_from_its_schema_and_the_config()
    {
        $this->assertSame(['data' => ['blocks' => 'articles', 'sections.*.blocks' => 'articles']], BlockPaths::of(new Article));
        $this->assertSame(['data' => ['sections.*.blocks' => 'articles']], BlockPaths::of(new Project));
        // A list of paths is of the pages' set
        config(['site.blocks.models' => [Project::class => ['data.blocks', 'data.sections.*.blocks']]]);
        $this->assertSame(['data' => ['blocks' => 'pages', 'sections.*.blocks' => 'pages']], BlockPaths::of(new Project));
        $this->assertSame(['data' => ['blocks' => 'pages']], BlockPaths::of(new Page));
    }

    public function test_the_lists_at_a_path_are_mapped_with_their_concrete_path()
    {
        $paths = [];
        $data = BlockPaths::map(
            ['sections' => [['blocks' => [1]], ['title' => 'No blocks'], ['blocks' => [2, 3]]]],
            'sections.*.blocks',
            function (array $blocks, string $path) use (&$paths) {
                $paths[] = $path;

                return array_reverse($blocks);
            },
        );

        $this->assertSame(['sections.0.blocks', 'sections.2.blocks'], $paths);
        $this->assertSame([3, 2], $data['sections'][2]['blocks']);
        $this->assertSame(['title' => 'No blocks'], $data['sections'][1]);
    }

    public function test_the_page_schema_keeps_the_pages_set()
    {
        $blocks = (new Page)->jsonDataSchema('data')?->getProperty('blocks');

        $this->assertInstanceOf(BlocksType::class, $blocks);
        $this->assertSame(BlockRegistry::PAGES, $blocks->set);
        $this->assertSame(['text', 'stack'], array_keys($blocks->getOf() instanceof UnionType ? $blocks->getOf()->getVariants() : []));
    }
}
