<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Panneau\BlockTypes;
use Folklore\Panneau\Fields\Blocks;
use Folklore\Panneau\PanneauServiceProvider;
use Folklore\Tests\TestCase;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Panneau\Fields\BlockType;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Forms\Form;
use Panneau\Forms\FormMode;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;

/**
 * The ids that the blocks of a `Blocks` field keep when they are saved, wherever the field is in
 * the form: at the top, in a group, in a repeater, in a block (#198).
 */
class BlocksFieldIdsTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), PanneauServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(BlockTypes::class)->register(fn () => [
            BlockType::make('text', 'Text', [Text::make('body')]),
            BlockType::make('stack', 'Stack', [Blocks::make('blocks')]),
            BlockType::make('hero', 'Hero', [Group::make('hero')->fields([Blocks::make('blocks')->onlyTypes('text')])]),
        ]);
    }

    /**
     * Saves values as Panneau updates an item: validated, then prepared for the repository.
     *
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function update(array $fields, object $item, array $values): array
    {
        $validated = Form::validate(
            $this->app->make(ValidationFactory::class),
            $fields,
            $values,
            new ValidationContext(FormMode::Update, ['fr', 'en'], true, $item),
        );

        return Form::prepare($fields, $validated, new SaveContext(FormMode::Update, $item));
    }

    /**
     * @return array{type: string, body: string, id?: string}
     */
    private static function text(?string $id, string $body = 'Text'): array
    {
        return [...($id !== null ? ['id' => $id] : []), 'type' => 'text', 'body' => $body];
    }

    /**
     * @return list<Field>
     */
    private static function sections(): array
    {
        return [Repeater::make('sections')->fields([Text::make('title'), Blocks::make('blocks')])];
    }

    public function test_the_blocks_of_a_repeater_keep_their_ids_when_saved_again()
    {
        $sections = [
            ['title' => 'One', 'blocks' => [self::text('a1'), self::text('a2')]],
            ['title' => 'Two', 'blocks' => [self::text('b1')]],
        ];
        $item = (object) ['sections' => $sections];

        $saved = $this->update(self::sections(), $item, ['sections' => $sections]);
        $this->assertSame($sections, $saved['sections']);

        // Again, with what was saved
        $item = (object) ['sections' => $saved['sections']];
        $this->assertSame($sections, $this->update(self::sections(), $item, ['sections' => $saved['sections']])['sections']);
    }

    public function test_the_blocks_of_a_repeater_are_not_those_of_the_items_blocks_method()
    {
        // An entity with blocks of its own: those of its sections aren't among them
        $item = new class
        {
            /**
             * @var list<array<string, mixed>>
             */
            public array $sections = [['title' => 'One', 'blocks' => [['id' => 'a1', 'type' => 'text', 'body' => 'Text']]]];

            /**
             * @return list<array<string, string>>
             */
            public function blocks(): array
            {
                return [['id' => 't1', 'type' => 'text', 'body' => 'Top']];
            }
        };

        $saved = $this->update(self::sections(), $item, ['sections' => [
            ['title' => 'One', 'blocks' => [self::text('a1'), self::text('t1')]],
        ]]);

        $this->assertSame([self::text('a1'), self::text(null)], $saved['sections'][0]['blocks']);
    }

    public function test_the_blocks_of_a_group_keep_their_ids_when_saved_again()
    {
        $fields = [Group::make('content')->fields([Text::make('title'), Blocks::make('blocks')])];
        $content = ['title' => 'Content', 'blocks' => [self::text('a1'), self::text('a2')]];
        $item = (object) ['content' => $content];

        $saved = $this->update($fields, $item, ['content' => $content]);
        $this->assertSame($content, $saved['content']);

        $item = (object) ['content' => $saved['content']];
        $this->assertSame($content, $this->update($fields, $item, ['content' => $saved['content']])['content']);
    }

    public function test_a_nested_field_with_another_name_keeps_the_ids_of_its_blocks()
    {
        $fields = [Group::make('content')->fields([Blocks::make('items')])];
        $item = (object) ['content' => ['items' => [self::text('a1')]]];

        $saved = $this->update($fields, $item, ['content' => ['items' => [self::text('a1'), self::text('x1')]]]);

        $this->assertSame([self::text('a1'), self::text(null)], $saved['content']['items']);
    }

    public function test_a_nested_block_keeps_an_id_only_if_it_is_one_of_the_items_blocks_once()
    {
        $item = (object) ['sections' => [
            ['title' => 'One', 'blocks' => [self::text('a1')]],
            ['title' => 'Two', 'blocks' => [self::text('b1')]],
        ]];

        $saved = $this->update(self::sections(), $item, ['sections' => [
            // The id of a block of another item, and a block twice
            ['title' => 'One', 'blocks' => [self::text('other'), self::text('a1', 'Mine'), self::text('a1', 'A copy')]],
            // A copy in another section, and a block moved from one section to the other
            ['title' => 'Two', 'blocks' => [self::text('a1', 'Another copy')]],
            ['title' => 'Three', 'blocks' => [self::text('b1', 'Moved')]],
        ]]);

        $this->assertSame([
            ['title' => 'One', 'blocks' => [self::text(null, 'Text'), self::text('a1', 'Mine'), self::text(null, 'A copy')]],
            ['title' => 'Two', 'blocks' => [self::text(null, 'Another copy')]],
            ['title' => 'Three', 'blocks' => [self::text('b1', 'Moved')]],
        ], $saved['sections']);
    }

    public function test_a_field_at_the_top_and_a_nested_field_do_not_take_each_others_ids()
    {
        $fields = [Blocks::make('blocks'), ...self::sections()];
        $item = (object) [
            'blocks' => [self::text('t1'), self::text('t2')],
            'sections' => [['title' => 'One', 'blocks' => [self::text('s1'), self::text('s2')]]],
        ];

        $saved = $this->update($fields, $item, [
            'blocks' => [self::text('t1'), self::text('s1')],
            'sections' => [['title' => 'One', 'blocks' => [self::text('s1'), self::text('t2'), self::text('s2')]]],
        ]);

        $this->assertSame([self::text('t1'), self::text(null)], $saved['blocks']);
        $this->assertSame([self::text('s1'), self::text(null), self::text('s2')], $saved['sections'][0]['blocks']);
    }

    public function test_an_id_stored_under_two_fields_is_kept_once_in_a_save()
    {
        $fields = [Blocks::make('blocks'), ...self::sections()];
        $item = (object) [
            'blocks' => [self::text('same')],
            'sections' => [['title' => 'One', 'blocks' => [self::text('same')]]],
        ];

        $saved = $this->update($fields, $item, [
            'blocks' => [self::text('same')],
            'sections' => [['title' => 'One', 'blocks' => [self::text('same')]]],
        ]);

        $this->assertSame([self::text('same')], $saved['blocks']);
        $this->assertSame([self::text(null)], $saved['sections'][0]['blocks']);
    }

    public function test_the_blocks_of_the_blocks_of_a_nested_field_keep_their_ids()
    {
        $stack = fn (array $blocks): array => ['id' => 'k1', 'type' => 'stack', 'blocks' => $blocks];
        $item = (object) ['sections' => [['title' => 'One', 'blocks' => [$stack([self::text('n1'), self::text('n2')]), self::text('a1')]]]];

        $saved = $this->update(self::sections(), $item, ['sections' => [['title' => 'One', 'blocks' => [
            // A block of the stack taken out of it, one that stays, and one that isn't the item's
            self::text('n1'),
            $stack([self::text('n2'), self::text('other'), self::text('a1')]),
        ]]]]);

        $this->assertSame([
            self::text('n1'),
            $stack([self::text('n2'), self::text(null), self::text('a1')]),
        ], $saved['sections'][0]['blocks']);
    }

    public function test_the_blocks_of_blocks_at_the_top_keep_their_ids_as_before()
    {
        $stack = fn (array $blocks): array => ['id' => 'k1', 'type' => 'stack', 'blocks' => $blocks];
        $item = new class
        {
            /**
             * @return list<array<string, mixed>>
             */
            public function blocks(): array
            {
                return [
                    ['id' => 't1', 'type' => 'text', 'body' => 'Text'],
                    ['id' => 'k1', 'type' => 'stack', 'blocks' => [['id' => 'n1', 'type' => 'text', 'body' => 'Text']]],
                ];
            }
        };

        $saved = $this->update([Blocks::make('blocks')], $item, ['blocks' => [
            // The nested block wins the id that a block of the level above also has
            $stack([self::text('n1'), self::text('t1'), self::text('other')]),
            self::text('t1'),
            self::text('n1'),
        ]]);

        $this->assertSame([
            $stack([self::text('n1'), self::text('t1'), self::text(null)]),
            self::text(null),
            self::text(null),
        ], $saved['blocks']);
    }

    public function test_the_blocks_of_a_group_of_a_block_keep_their_ids()
    {
        $hero = fn (array $blocks): array => ['id' => 'h1', 'type' => 'hero', 'hero' => ['blocks' => $blocks]];
        $item = (object) ['blocks' => [$hero([self::text('g1')]), self::text('t1')]];

        $saved = $this->update([Blocks::make('blocks')], $item, ['blocks' => [
            $hero([self::text('g1'), self::text('t1'), self::text('other')]),
            self::text('t1'),
        ]]);

        $this->assertSame([$hero([self::text('g1'), self::text(null), self::text(null)]), self::text('t1')], $saved['blocks']);
    }

    public function test_the_blocks_of_each_locale_of_a_localized_field_keep_their_ids()
    {
        $fields = [Blocks::make('content')->localized()];
        $item = (object) ['content' => ['fr' => [self::text('f1')], 'en' => [self::text('e1')]]];

        $saved = $this->update($fields, $item, ['content' => [
            'fr' => [self::text('f1'), self::text('other')],
            'en' => [self::text('e1'), self::text('f1')],
        ]]);

        $this->assertSame([
            'fr' => [self::text('f1'), self::text(null)],
            'en' => [self::text('e1'), self::text(null)],
        ], $saved['content']);
    }

    public function test_resolve_using_still_gives_the_blocks_whose_ids_a_nested_field_keeps()
    {
        $fields = [Repeater::make('sections')->fields([
            Blocks::make('blocks')->resolveUsing(fn (object $item): array => $item->kept),
        ])];
        $item = (object) [
            'kept' => [self::text('k1')],
            'sections' => [['blocks' => [self::text('a1')]]],
        ];

        $saved = $this->update($fields, $item, ['sections' => [['blocks' => [self::text('k1'), self::text('a1')]]]]);

        $this->assertSame([self::text('k1'), self::text(null)], $saved['sections'][0]['blocks']);
    }

    public function test_the_fields_of_the_types_of_a_repeater_each_find_their_ids_at_the_same_path()
    {
        $fields = [Repeater::make('sections')->types([
            BlockType::make('plain', 'Plain', [Blocks::make('blocks')->onlyTypes('text')]),
            BlockType::make('empty', 'Empty', [Blocks::make('blocks')->resolveUsing(fn (): array => [])]),
            BlockType::make('rich', 'Rich', [Blocks::make('blocks')]),
        ])];
        $sections = [
            ['type' => 'plain', 'blocks' => [self::text('a1')]],
            ['type' => 'empty', 'blocks' => []],
            ['type' => 'rich', 'blocks' => [['id' => 'k1', 'type' => 'stack', 'blocks' => [self::text('n1')]], self::text('b1')]],
        ];

        $this->assertSame($sections, $this->update($fields, (object) ['sections' => $sections], ['sections' => $sections])['sections']);
    }

    public function test_the_ids_are_found_through_collections_and_objects()
    {
        $item = (object) ['sections' => collect([
            (object) ['title' => 'One', 'blocks' => collect([['id' => 7, 'type' => 'text', 'body' => 'Text']])],
        ])];

        $saved = $this->update(self::sections(), $item, ['sections' => [['title' => 'One', 'blocks' => [self::text('7'), self::text('8')]]]]);

        $this->assertSame([self::text('7'), self::text(null)], $saved['sections'][0]['blocks']);
    }

    public function test_no_id_is_kept_without_an_item()
    {
        $fields = [Blocks::make('blocks'), ...self::sections()];
        $values = ['blocks' => [self::text('t1')], 'sections' => [['title' => 'One', 'blocks' => [self::text('s1')]]]];

        // A create, and values that are validated but never prepared for a save, as an action's
        $validated = Form::validate($this->app->make(ValidationFactory::class), $fields, $values, new ValidationContext(FormMode::Create, ['fr', 'en']));
        $expected = ['blocks' => [self::text(null)], 'sections' => [['title' => 'One', 'blocks' => [self::text(null)]]]];

        $this->assertSame($expected, $validated);
        $this->assertSame($expected, Form::prepare($fields, $validated, new SaveContext(FormMode::Create)));
    }

    public function test_a_nested_field_reads_its_blocks_where_it_is()
    {
        $item = new class
        {
            /**
             * @var list<array<string, mixed>>
             */
            public array $sections = [['title' => 'One', 'blocks' => [['id' => 'a1', 'type' => 'text', 'body' => 'Nested']]]];

            /**
             * @var array<string, mixed>
             */
            public array $content = ['blocks' => [['id' => 'c1', 'type' => 'text', 'body' => 'Grouped']]];

            /**
             * @return list<array<string, string>>
             */
            public function blocks(): array
            {
                return [['id' => 't1', 'type' => 'text', 'body' => 'Top']];
            }
        };

        $this->assertSame(
            [['title' => 'One', 'blocks' => [self::text('a1', 'Nested')]]],
            self::sections()[0]->resolve($item),
        );
        $this->assertSame(
            ['blocks' => [self::text('c1', 'Grouped')]],
            Group::make('content')->fields([Blocks::make('blocks')])->resolve($item),
        );
    }
}
