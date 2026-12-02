<?php

namespace Folklore\Tests\Feature\Pages;

use Folklore\Entities\Block;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\UnionType;
use Folklore\Models\Page;
use Folklore\Pages\BlockPaths;
use Folklore\Pages\BlockRegistry;
use Folklore\Pages\BlocksType;
use Folklore\Pages\InvalidBlockSchema;
use Folklore\Tests\Feature\Pages\Fixtures\Article;
use Folklore\Tests\Feature\Pages\Fixtures\BrokenSchema;
use Folklore\Tests\Feature\Pages\Fixtures\ColumnsBlock;
use Folklore\Tests\Feature\Pages\Fixtures\Project;
use Folklore\Tests\Feature\Pages\Fixtures\QuoteBlock;
use Folklore\Tests\Feature\Pages\Fixtures\StackBlock;
use Folklore\Tests\Feature\Pages\Fixtures\TextBlock;
use Illuminate\Database\Eloquent\Model;

/**
 * One set of block types for the site, `site.blocks` (docs/decisions/0026), restricted per
 * list in a model's schema with `Json::blocks()->onlyTypes()` and `exceptTypes()`, and the
 * lists of a model's blocks, found in its schema.
 */
class BlockTypesPerModelTest extends BlocksPerModelTestCase
{
    private function registry(): BlockRegistry
    {
        return $this->app->make(BlockRegistry::class);
    }

    /**
     * @return list<string>
     */
    private function variants(mixed $node): array
    {
        $this->assertInstanceOf(BlocksType::class, $node);
        $union = $node->getOf();

        return $union instanceof UnionType ? array_keys($union->getVariants()) : [];
    }

    public function test_the_types_are_the_sites()
    {
        $this->assertSame(BlockRegistry::CONFIG, BlockRegistry::configKey(config()));
        $this->assertSame(['text', 'stack', 'quote'], array_keys($this->registry()->types()));
        $this->assertSame(BlockRegistry::DEPTH, $this->registry()->depth());
    }

    public function test_the_deprecated_pages_blocks_is_read_while_site_blocks_has_no_types()
    {
        config([
            'site.blocks' => ['types' => [], 'depth' => 3],
            'site.pages.blocks' => ['types' => ['text' => TextBlock::class], 'depth' => 2],
        ]);

        $this->assertSame(BlockRegistry::DEPRECATED_CONFIG, BlockRegistry::configKey(config()));
        $this->assertSame(['text'], array_keys($this->registry()->types()));
        $this->assertSame(2, $this->registry()->depth());
    }

    public function test_site_blocks_wins_when_both_keys_have_types()
    {
        config([
            'site.blocks.depth' => 2,
            'site.pages.blocks' => ['types' => ['text' => TextBlock::class], 'depth' => 1],
        ]);

        $this->assertSame(BlockRegistry::CONFIG, BlockRegistry::configKey(config()));
        $this->assertSame(['text', 'stack', 'quote'], array_keys($this->registry()->types()));
        $this->assertSame(2, $this->registry()->depth());
    }

    public function test_a_type_that_is_no_block_class_is_refused_with_its_key()
    {
        config(['site.blocks.types' => ['quote' => Article::class]]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('site.blocks.types');

        $this->registry()->types();
    }

    public function test_json_blocks_is_a_list_of_the_union_of_the_sites_types()
    {
        $list = Json::blocks();

        $this->assertSame(['text', 'stack', 'quote'], $this->variants($list));
        $this->assertSame(3, $list->getDepth());
        $this->assertSame(['text', 'stack', 'quote'], $list->getTypes());

        $shallow = Json::blocks(1);
        $this->assertSame(1, $shallow->getDepth());
        $this->assertSame(['text', 'quote'], $this->variants($shallow));
    }

    public function test_only_types_and_except_types_restrict_the_list()
    {
        $this->assertSame(['stack', 'quote'], $this->variants(Json::blocks()->onlyTypes('quote', 'stack')));
        $this->assertSame(['quote'], $this->variants(Json::blocks()->onlyTypes(['quote', 'stack'])->onlyTypes('quote', 'text')));
        $this->assertSame(['text'], $this->variants(Json::blocks()->exceptTypes('stack')->exceptTypes(['quote'])));
        $this->assertSame(['stack'], $this->variants(Json::blocks()->onlyTypes('stack', 'quote')->exceptTypes('quote')));
        $this->assertSame([], $this->variants(Json::blocks()->onlyTypes('missing')));
    }

    public function test_the_blocks_of_a_block_are_not_restricted_by_its_list()
    {
        // A list of stacks only: the stacks hold any type, down to the depth
        $list = Json::blocks()->onlyTypes('stack')->depth(2);
        $this->assertSame(2, $list->getDepth());

        $union = $list->getOf();
        $this->assertInstanceOf(UnionType::class, $union);
        $nested = $union->getVariant('stack')?->getProperty('blocks');
        $this->assertSame(['text', 'quote'], $this->variants($nested));
    }

    public function test_a_container_type_restricts_its_own_blocks_under_any_key()
    {
        config(['site.blocks.types.columns' => ColumnsBlock::class]);

        $union = Json::blocks()->getOf();
        $this->assertInstanceOf(UnionType::class, $union);
        $columns = $union->getVariant('columns');
        $this->assertNotNull($columns);

        $paths = BlockPaths::in($columns);
        $this->assertSame(['columns.*.items'], array_keys($paths));
        $this->assertSame(['text', 'stack', 'quote'], $paths['columns.*.items']->getTypes());
        // The stack's blocks are not restricted by the columns': they offer columns
        $stack = $union->getVariant('stack')?->getProperty('blocks');
        $this->assertSame(['text', 'stack', 'quote', 'columns'], $this->variants($stack));
    }

    public function test_the_blocks_of_a_block_are_read_with_the_sites_types()
    {
        $blocks = $this->registry()->toEntities([
            ['id' => '1', 'type' => 'stack', 'blocks' => [['id' => '2', 'type' => 'quote', 'quote' => 'Nested'], ['type' => 'unknown']]],
        ]);

        $stack = $blocks[0];
        $this->assertInstanceOf(StackBlock::class, $stack);
        $quote = $stack->blocks()[0];
        $this->assertInstanceOf(QuoteBlock::class, $quote);
        $this->assertSame('Nested', $quote->quote());
        $this->assertSame(Block::class, $stack->blocks()[1]::class);
    }

    public function test_the_lists_of_a_model_come_from_its_schema()
    {
        $article = BlockPaths::of(new Article);
        $this->assertSame(['blocks', 'sections.*.blocks'], array_keys($article['data']));
        $this->assertSame(['stack', 'quote'], $article['data']['blocks']->getTypes());
        $this->assertSame(2, $article['data']['sections.*.blocks']->getDepth());

        $this->assertSame(['sections.*.blocks'], array_keys(BlockPaths::of(new Project)['data']));
        $this->assertSame(['blocks'], array_keys(BlockPaths::of(new Page)['data']));
        // A model without a schema has no blocks
        $this->assertSame([], BlockPaths::of(new class extends Model
        {
            protected $casts = ['data' => 'array'];
        }));
    }

    public function test_a_schema_that_cant_be_read_throws_instead_of_leaving_the_blocks_out()
    {
        $this->expectException(InvalidBlockSchema::class);
        $this->expectExceptionMessage('$data can\'t be read to find its blocks: The schema is broken.');

        BlockPaths::of(new BrokenSchema);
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

    public function test_the_lists_of_a_variant_of_a_union_are_kept_to_that_variant()
    {
        // Under the same key: a list of blocks in one variant, a list of strings in another,
        // and a list of other blocks in a third
        $schema = Json::object([
            'sections' => Json::list(Json::union('type', [
                'blocks' => Json::object(['items' => Json::blocks()->onlyTypes('quote')]),
                'tags' => Json::object(['items' => Json::list(Json::string())]),
                'stacks' => Json::object(['items' => Json::blocks()->onlyTypes('stack')->depth(2)]),
            ])),
        ]);

        $paths = BlockPaths::in($schema);
        $this->assertSame(['sections.*[type=blocks].items', 'sections.*[type=stacks].items'], array_keys($paths));
        $this->assertSame(['quote'], $paths['sections.*[type=blocks].items']->getTypes());
        $this->assertSame(['stack'], $paths['sections.*[type=stacks].items']->getTypes());

        $data = [
            'sections' => [
                ['type' => 'blocks', 'items' => [['type' => 'quote']]],
                ['type' => 'tags', 'items' => ['news', 'sports']],
                ['type' => 'stacks', 'items' => [['type' => 'stack']]],
                ['items' => ['no type']],
            ],
        ];
        $mapped = [];
        foreach ($paths as $path => $list) {
            $data = BlockPaths::map($data, $path, function (array $blocks, string $concrete) use ($list, &$mapped) {
                $mapped[] = $concrete;

                return array_map(fn (array $block) => [...$block, 'list' => $list->getTypes()], $blocks);
            });
        }

        $this->assertSame(['sections.0.items', 'sections.2.items'], $mapped);
        $this->assertSame([['type' => 'quote', 'list' => ['quote']]], $data['sections'][0]['items']);
        $this->assertSame(['news', 'sports'], $data['sections'][1]['items']);
        $this->assertSame([['type' => 'stack', 'list' => ['stack']]], $data['sections'][2]['items']);
        $this->assertSame(['no type'], $data['sections'][3]['items']);
    }

    public function test_a_union_at_the_root_or_under_a_property_keeps_its_condition()
    {
        $root = Json::union('kind', [
            'story' => Json::object(['body' => Json::blocks()]),
            'link' => Json::object(['body' => Json::list(Json::string())]),
        ]);
        $this->assertSame(['[kind=story].body'], array_keys(BlockPaths::in($root)));
        $this->assertSame(['kind' => 'link', 'body' => [1]], BlockPaths::map(['kind' => 'link', 'body' => [1]], '[kind=story].body', fn (array $items) => []));
        $this->assertSame(['kind' => 'story', 'body' => []], BlockPaths::map(['kind' => 'story', 'body' => [1]], '[kind=story].body', fn (array $items) => []));

        $property = Json::object(['hero' => Json::union('type', [
            'video' => Json::object(['blocks' => Json::blocks()]),
            'image' => Json::object(['caption' => Json::string()]),
        ])]);
        $this->assertSame(['hero[type=video].blocks'], array_keys(BlockPaths::in($property)));
        $this->assertSame(
            ['hero' => ['type' => 'image', 'blocks' => [1]]],
            BlockPaths::map(['hero' => ['type' => 'image', 'blocks' => [1]]], 'hero[type=video].blocks', fn (array $items) => []),
        );
    }

    public function test_the_page_schema_offers_all_the_types()
    {
        $this->assertSame(['text', 'stack', 'quote'], $this->variants((new Page)->jsonDataSchema('data')?->getProperty('blocks')));
    }

    public function test_ids_are_given_where_the_schema_of_each_type_declares_blocks()
    {
        config(['site.blocks.types.columns' => ColumnsBlock::class]);

        $blocks = $this->registry()->withIds([
            ['type' => 'columns', 'columns' => [['width' => 1, 'items' => [['type' => 'text'], ['id' => 'kept', 'type' => 'quote']]]]],
            ['type' => 'stack', 'blocks' => [['type' => 'text']]],
            // A type the site doesn't have: its `blocks` are still given ids
            ['type' => 'unknown', 'blocks' => [['type' => 'text']]],
        ]);

        $this->assertMatchesRegularExpression('/^blk_[0-9a-z]{26}$/', $blocks[0]['id']);
        $this->assertMatchesRegularExpression('/^blk_/', $blocks[0]['columns'][0]['items'][0]['id']);
        $this->assertSame('kept', $blocks[0]['columns'][0]['items'][1]['id']);
        $this->assertMatchesRegularExpression('/^blk_/', $blocks[1]['blocks'][0]['id']);
        $this->assertMatchesRegularExpression('/^blk_/', $blocks[2]['blocks'][0]['id']);
    }
}
