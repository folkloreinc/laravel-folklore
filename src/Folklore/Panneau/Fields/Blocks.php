<?php

namespace Folklore\Panneau\Fields;

use ArrayObject;
use Closure;
use Folklore\Contracts\Entities\Block as BlockContract;
use Folklore\Contracts\Entities\HasBlocks;
use Folklore\Contracts\Entities\ToEntity;
use Folklore\Pages\BlockRegistry;
use Folklore\Panneau\BlockTypes;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;
use Panneau\Fields\BlockType;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Media;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Forms\RuleSet;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;
use Panneau\Media\MediaTransform;
use Panneau\Resources\ItemSerializer;
use Panneau\Resources\MediaResource;
use Panneau\Resources\ResourceRegistry;

/**
 * The blocks of a page, or of a block: a Panneau `repeater` of typed blocks
 * (docs/decisions/0022).
 *
 * Its types are those of the `BlockTypes` registry, or those given to `types()`, narrowed with
 * `onlyTypes()` and `exceptTypes()`. A type with a `Blocks` field among its fields nests
 * blocks: `maxDepth()` limits how deep, and a type whose blocks would be deeper than the limit
 * isn't offered.
 *
 * Blocks are read from the item's `blocks()` (`HasBlocks`, or an entity with that method), from
 * Folklore's block entities or models, or from arrays. Saved blocks keep their id, so that a block
 * keeps its identity across saves (the pages repository stores it in the page's JSON,
 * docs/decisions/0023): an id is kept only if it is one of the blocks that the item has where
 * the field is, once in a save. The field can be
 * in a group or a repeater (`sections.*.blocks`): the ids are those of the item's blocks at
 * that path (#198).
 */
class Blocks extends Repeater
{
    /**
     * The levels of blocks when neither a field (`maxDepth()`) nor `site.blocks.depth` sets
     * them: the blocks of the field, and two levels of blocks within them.
     */
    public const DEFAULT_MAX_DEPTH = 3;

    /**
     * The types given to `types()`. Null: the registry's.
     *
     * @var list<BlockType>|null
     *
     * @internal
     */
    protected ?array $givenTypes = null;

    /**
     * @var list<string>|null
     *
     * @internal
     */
    protected ?array $onlyTypes = null;

    /**
     * @var list<string>
     *
     * @internal
     */
    protected array $exceptTypes = [];

    /**
     * @internal
     */
    protected ?int $maxDepth = null;

    /**
     * The level of the field's blocks: 1 for a field of a resource, 2 for a field of one of
     * its blocks…
     *
     * @internal
     */
    protected int $level = 1;

    /**
     * The `Blocks` field whose block has this field, for a nested field.
     *
     * @internal
     */
    protected ?Blocks $parentField = null;

    /**
     * The ids of the item's blocks where the field is, and those that the blocks of the save
     * kept so far, in every `Blocks` field of the form, while the outermost field prepares the
     * values of a save.
     *
     * @var array{allowed: array<string, true>, kept: ArrayObject<string, true>}|null
     */
    private ?array $ids = null;

    /**
     * The types of the field, instead of the registry's.
     *
     * @param  list<BlockType>  $types
     */
    public function types(array $types): static
    {
        $this->givenTypes = $types;
        $this->types = null;

        return $this;
    }

    /**
     * Only offers these types, by id.
     *
     * @param  string|list<string>  ...$types
     */
    public function onlyTypes(string|array ...$types): static
    {
        $this->onlyTypes = self::flatten($types);
        $this->types = null;

        return $this;
    }

    /**
     * Doesn't offer these types, by id.
     *
     * @param  string|list<string>  ...$types
     */
    public function exceptTypes(string|array ...$types): static
    {
        $this->exceptTypes = array_values(array_unique([...$this->exceptTypes, ...self::flatten($types)]));
        $this->types = null;

        return $this;
    }

    /**
     * The levels of blocks, counted from this field, whose blocks are the first, as in 1.x:
     * `maxDepth(1)` nests no blocks, and `maxDepth(2)` on the field of a block lets its
     * blocks have blocks of their own only if those don't nest. The smallest limit of the
     * field and of the fields it is nested in applies.
     */
    public function maxDepth(int $depth): static
    {
        if ($depth < 1) {
            throw new LogicException('The maximum depth of blocks is at least 1.');
        }
        $this->maxDepth = $depth;
        $this->types = null;

        return $this;
    }

    /**
     * The level of the field's blocks, from 1 for a field of a resource.
     */
    public function level(): int
    {
        return $this->level;
    }

    /**
     * The deepest level of blocks the field allows, counted from the outermost field: the
     * smallest of the limits that this field and those it is nested in set, or the depth of
     * the site's block types (`site.blocks.depth`, `DEFAULT_MAX_DEPTH` by default) when none
     * does, as the schema of `Json::blocks()` (docs/decisions/0026).
     */
    public function depthLimit(): int
    {
        $limits = [];
        for ($field = $this; $field !== null; $field = $field->parentField) {
            if ($field->maxDepth !== null) {
                $limits[] = $field->level + $field->maxDepth - 1;
            }
        }

        return count($limits) > 0 ? min($limits) : app(BlockRegistry::class)->depth();
    }

    /**
     * The types the field offers, with their nested `Blocks` fields at the next level.
     *
     * @return list<BlockType>
     */
    public function blockTypes(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }

        $types = [];
        foreach ($this->givenTypes ?? app(BlockTypes::class)->all() as $type) {
            $id = $type->id();
            if (($this->onlyTypes !== null && ! in_array($id, $this->onlyTypes, true)) || in_array($id, $this->exceptTypes, true)) {
                continue;
            }
            $fields = $type->getFields();
            $nests = count(array_filter($fields, fn (Field $field): bool => $field instanceof self)) > 0;
            if ($nests && $this->level + 1 > $this->depthLimit()) {
                continue;
            }
            $types[] = $nests
                ? (clone $type)->fields(array_map(fn (Field $field): Field => $field instanceof self ? $field->nestedIn($this) : $field, $fields))
                : $type;
        }

        return $this->types = $types;
    }

    /**
     * A copy of the field for the blocks of a block of another field, one level deeper.
     *
     * @internal
     */
    protected function nestedIn(Blocks $parent): static
    {
        $nested = clone $this;
        $nested->parentField = $parent;
        $nested->level = $parent->level + 1;
        $nested->types = null;
        $nested->ids = null;

        return $nested;
    }

    /**
     * The blocks of an item: for a field named `blocks`, the item's `blocks()`, as a page has
     * them (`HasBlocks`), or an entity of the site with a `blocks()` method.
     */
    public function resolve(object $item): mixed
    {
        $blocks = $this->resolveUsing === null ? $this->blocksOfItem($item) : null;

        return $blocks !== null ? $this->serialize($blocks) : parent::resolve($item);
    }

    /**
     * The `blocks()` of an item, for a field named `blocks` at the top of the item: an entity,
     * not a model, whose `blocks()` is a relation. Null for other items.
     */
    private function blocksOfItem(object $item, ?string $name = null): mixed
    {
        if (($name ?? $this->name) !== 'blocks' || $item instanceof Model) {
            return null;
        }
        if ($item instanceof HasBlocks) {
            return $item->blocks();
        }

        return method_exists($item, 'blocks') ? $item->blocks() : null;
    }

    /**
     * Finds at once the related items and the media that the blocks of these items refer to, at
     * every level of blocks: one query per related resource or library for all of them, which
     * their serialization then reads, in this request. Without it, the blocks of each item find
     * theirs when they are serialized, at once for every level of blocks of the item (#134).
     *
     * The adapter of Folklore's repositories calls it before a list is serialized
     * (`EntitiesRepository::preloadFields()`). A repository of another kind that has a `Blocks`
     * field can call it from its own `preloadFields()` (Panneau's `PreloadsFields`).
     *
     * @param  iterable<object>  $items
     */
    public function preload(iterable $items): void
    {
        $values = [];
        foreach ($items as $item) {
            $values[] = $this->valueOfItem($item);
        }
        $this->lookUp($values);
    }

    /**
     * Queues the ids that the blocks of these values hold, at every level, then finds them.
     *
     * @param  list<mixed>  $values
     */
    private function lookUp(array $values): void
    {
        $lookups = BlockLookups::current();
        $collecting = $lookups->collecting;
        $lookups->collecting = true;
        try {
            foreach ($values as $value) {
                $this->serialize($value);
            }
        } finally {
            $lookups->collecting = $collecting;
        }
        if (! $collecting) {
            $lookups->load();
        }
    }

    /**
     * The value of the field that `resolve()` serializes for an item.
     */
    private function valueOfItem(object $item): mixed
    {
        if ($this->resolveUsing !== null) {
            return ($this->resolveUsing)($item, $this);
        }

        return $this->blocksOfItem($item) ?? data_get($item, $this->name);
    }

    public function serialize(mixed $value): mixed
    {
        $blocks = $this->blocksOf($value);
        if ($blocks === null) {
            return $value;
        }

        $this->blockTypes();
        $lookups = BlockLookups::current();
        if (! $lookups->collecting && $lookups->depth === 0) {
            // The related items and media of every level of blocks, found at once, unless
            // `preload()` found them
            $this->lookUp([$blocks]);
        }
        $lookups->depth++;
        try {
            $serialized = parent::serialize($this->withMediaIds($blocks));
            if (! is_array($serialized)) {
                return $serialized;
            }
            $serialized = $this->withMediaReferences($this->withReferences($serialized, $lookups), $lookups);
            if ($lookups->collecting) {
                return $serialized;
            }
        } finally {
            $lookups->depth--;
        }
        foreach ($blocks as $index => $block) {
            if (! is_array($serialized[$index] ?? null)) {
                continue;
            }
            $id = self::idOf($block['id'] ?? null);
            if ($id !== null) {
                $serialized[$index] = ['id' => $id, ...$serialized[$index]];
            }
        }

        return $serialized;
    }

    protected function typeDefinition(): array
    {
        $this->blockTypes();

        return parent::typeDefinition();
    }

    protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
    {
        $this->blockTypes();
        parent::collectNestedRules($rules, $path, $value, $context);
        $rules->add($path.'.*.id', ['nullable', 'string']);
    }

    /**
     * Keeps the declared values of each block, and the id it was sent with when an item is
     * updated: `prepareValue()`, which knows where the field is, then keeps the ids of the
     * item's blocks only. Without an item, on a create or in the values of an action, no block
     * has an id.
     */
    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        $this->blockTypes();
        $extracted = parent::extractValue($value, $context);
        if ($context->item === null || ! is_array($value) || ! is_array($extracted)) {
            return $extracted;
        }
        foreach (array_values($value) as $index => $block) {
            $id = is_array($block) ? self::idOf($block['id'] ?? null) : null;
            if ($id !== null && is_array($extracted[$index] ?? null)) {
                $extracted[$index] = ['id' => $id, ...$extracted[$index]];
            }
        }

        return $extracted;
    }

    /**
     * Keeps the id of a block when it is one of the blocks that the item has where the field is,
     * and no other block of the save has it; the other blocks lose theirs.
     *
     * The outermost field finds the ids at its path, where a group or a repeater put it
     * (`sections.0.blocks`): the blocks of every block of a repeater (`sections.*.blocks`), and
     * the blocks of those blocks. The ids that are kept are shared by every `Blocks` field of
     * the save.
     */
    protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
    {
        $this->blockTypes();
        $previous = $this->ids;
        if ($this->parentField === null) {
            $this->ids = [
                'allowed' => $context->item !== null ? $this->idsOfItem($context->item, $path, $context) : [],
                'kept' => $context->shared(self::class.':kept', fn (): ArrayObject => new ArrayObject),
            ];
        }

        try {
            // The blocks of the blocks first: theirs are the ids they have
            $value = parent::prepareValue($value, $path, $context);
            if (! is_array($value)) {
                return $value;
            }
            foreach ($value as $index => $block) {
                if (! is_array($block) || ! array_key_exists('id', $block)) {
                    continue;
                }
                $id = self::idOf($block['id']);
                if ($id === null || ! $this->keep($id)) {
                    unset($block['id']);
                    $value[$index] = $block;
                }
            }

            return $value;
        } finally {
            $this->ids = $previous;
        }
    }

    public function prepareAbsent(string $path, SaveContext $context): void
    {
        $this->blockTypes();
        parent::prepareAbsent($path, $context);
    }

    /**
     * Whether a block keeps its id: it is one of the item's blocks, and no other block of the
     * save kept it.
     */
    private function keep(string $id): bool
    {
        $outermost = $this;
        while ($outermost->parentField !== null) {
            $outermost = $outermost->parentField;
        }
        $ids = $outermost->ids;
        if ($ids === null || ! isset($ids['allowed'][$id]) || isset($ids['kept'][$id])) {
            return false;
        }
        $ids['kept'][$id] = true;

        return true;
    }

    /**
     * The ids of the blocks that an item has at the path of the field, at every level: those of
     * the blocks that `resolveUsing()` gives, or of the item's blocks at that path, in every
     * block of the repeaters on the way. Found once per field and path in a save: the types of
     * a repeater can each have their own field at the same path.
     *
     * @return array<string, true>
     */
    private function idsOfItem(object $item, string $path, SaveContext $context): array
    {
        // The index of a block of a repeater: the blocks can move from one block to another
        $path = implode('.', array_map(
            fn (string $segment): string => ctype_digit($segment) ? '*' : $segment,
            explode('.', $path),
        ));

        return $context->shared(self::class.':ids:'.spl_object_id($this).':'.$path, function () use ($item, $path): array {
            if ($this->resolveUsing !== null) {
                return $this->idsOf(($this->resolveUsing)($item, $this));
            }
            $ids = [];
            foreach ($this->valuesAt($item, $path) as $value) {
                $ids += $this->idsOf($value);
            }

            return $ids;
        });
    }

    /**
     * The values that an item has at a path, where `*` is every entry of a list: the item's
     * `blocks()` for `blocks` at the top, as `resolve()` reads them, then the keys of its data.
     *
     * @return list<mixed>
     */
    private function valuesAt(object $item, string $path): array
    {
        $segments = explode('.', $path);
        $root = array_shift($segments);
        $values = [$this->blocksOfItem($item, $root) ?? data_get($item, $root)];
        foreach ($segments as $segment) {
            $next = [];
            foreach ($values as $value) {
                $value = self::plain($value);
                if ($segment !== '*') {
                    $next[] = data_get($value, $segment);
                } elseif (is_iterable($value)) {
                    foreach ($value as $entry) {
                        $next[] = $entry;
                    }
                }
            }
            $values = $next;
        }

        return $values;
    }

    /**
     * A value whose keys can be read: the entries of a collection, the data of a block.
     */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof Collection) {
            return $value->all();
        }
        if ($value instanceof ToEntity) {
            $value = $value->toEntity();
        }

        return $value instanceof BlockContract ? [...($value->data() ?? []), 'id' => $value->id(), 'type' => $value->type()] : $value;
    }

    /**
     * @return array<string, true>
     */
    private function idsOf(mixed $value): array
    {
        $ids = [];
        foreach ($this->blocksOf($value) ?? [] as $block) {
            $id = self::idOf($block['id'] ?? null);
            if ($id !== null) {
                $ids[$id] = true;
            }
            foreach ($this->typeOf($block)?->getFields() ?? [] as $field) {
                if ($field instanceof self) {
                    $ids += $field->idsOf($block[$field->name()] ?? null);
                }
            }
        }

        return $ids;
    }

    /**
     * Blocks as arrays: their values, with their `type` and their `id`. Null for a value that
     * isn't a list of blocks.
     *
     * @return list<array<array-key, mixed>>|null
     *
     * @internal
     */
    protected function blocksOf(mixed $value): ?array
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }
        if (! is_iterable($value)) {
            return null;
        }

        $blocks = [];
        foreach ($value as $block) {
            if ($block instanceof ToEntity) {
                $block = $block->toEntity();
            }
            $blocks[] = match (true) {
                $block instanceof BlockContract => [...($block->data() ?? []), 'id' => $block->id(), 'type' => $block->type()],
                $block instanceof Arrayable => $block->toArray(),
                is_array($block) => $block,
                default => [],
            };
        }

        return $blocks;
    }

    /**
     * @param  array<array-key, mixed>  $block
     */
    private function typeOf(array $block): ?BlockType
    {
        foreach ($this->blockTypes() as $type) {
            if ($type->id() === ($block['type'] ?? null)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Turns the values of the relation fields of the blocks into references
     * (`{ "id", "label" }`), as Panneau does for the relations of an item: the related items,
     * and the ids that blocks stored as is, found within the related resource's scope, with
     * one query per related resource for every block that the lookups collected (#134). While
     * they collect, the ids are queued and the blocks are left as they are.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     */
    private function withReferences(array $blocks, BlockLookups $lookups): array
    {
        $resources = app(ResourceRegistry::class);
        $serializer = app(ItemSerializer::class);

        // The relation fields of each block, and the ids to find per related resource
        $relations = [];
        $ids = [];
        foreach ($blocks as $index => $block) {
            if (! is_array($block)) {
                continue;
            }
            foreach ($this->typeOf($block)?->getFields() ?? [] as $field) {
                if (! $field instanceof Relation || ! isset($block[$field->name()])) {
                    continue;
                }
                $related = $field->relatedResource() !== null ? $resources->resolve($field->relatedResource()) : null;
                $relations[$index][$field->name()] = $related;
                $value = $block[$field->name()];
                foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $item) {
                    $id = self::idOf($item);
                    if ($id !== null && $related !== null) {
                        $ids[$related->id()][$id] = true;
                    }
                }
            }
        }

        foreach ($ids as $resource => $resourceIds) {
            foreach (array_keys($resourceIds) as $id) {
                $lookups->queue($resource, (string) $id);
            }
        }
        if ($lookups->collecting) {
            return $blocks;
        }
        // Found already, unless the blocks weren't collected
        $lookups->load();

        foreach ($relations as $index => $fields) {
            $block = $blocks[$index];
            if (! is_array($block)) {
                continue;
            }
            foreach ($fields as $name => $related) {
                $reference = function (mixed $item) use ($lookups, $related, $serializer): mixed {
                    $id = self::idOf($item);
                    if ($id !== null && $related !== null) {
                        $item = $lookups->item($related->id(), $id) ?? $item;
                    }

                    return is_object($item) ? $serializer->reference($related, $item) : $item;
                };
                $value = $block[$name];
                $block[$name] = is_array($value) && array_is_list($value) ? array_map($reference, $value) : $reference($value);
            }
            $blocks[$index] = $block;
        }

        return $blocks;
    }

    /**
     * Turns the values of the media fields of the blocks (`Media`, `Image`), and of the
     * repeaters and groups within them, into media references
     * (`{ "id", "resource", "label", "media", "transform" }`), as Panneau does for the media
     * fields of an item: the media items, and the `{ "id", "resource", "transform" }` that
     * blocks stored, or that the page's cast resolved with their edits (`withMediaIds()`), found
     * within their library's scope, with one query per library for every block that the lookups
     * collected (#134). A value keeps its `transform`, the edits of the image for this use. A
     * media that isn't in its library anymore keeps its id, library and transform. While the
     * lookups collect, the ids are queued and the blocks are left as they are.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     */
    private function withMediaReferences(array $blocks, BlockLookups $lookups): array
    {
        $resources = app(ResourceRegistry::class);
        $libraries = [];
        $librariesOf = function (Media $field) use ($resources, &$libraries): array {
            return $libraries[spl_object_id($field)] ??= self::librariesOf($resources, $field);
        };

        // The ids to find per library
        $ids = [];
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            self::mapMedia($this->typeOf($block)?->getFields() ?? [], $block, function (Media $field, mixed $value) use ($librariesOf, &$ids): mixed {
                foreach (self::mediaEntries($field, $value) as $entry) {
                    $id = is_array($entry) ? Media::idOf($entry) : null;
                    $library = is_array($entry) ? self::libraryOf($librariesOf($field), $entry) : null;
                    if ($id !== null && $library !== null) {
                        $ids[$library->id()][$id] = true;
                    }
                }

                return $value;
            });
        }

        foreach ($ids as $libraryId => $libraryIds) {
            foreach (array_keys($libraryIds) as $id) {
                $lookups->queue($libraryId, (string) $id);
            }
        }
        if ($lookups->collecting) {
            return $blocks;
        }
        // Found already, unless the blocks weren't collected
        $lookups->load();

        $references = function (Media $field, mixed $value) use ($librariesOf, $lookups, $resources): mixed {
            $libraries = $librariesOf($field);
            $reference = function (mixed $entry) use ($libraries, $lookups, $resources): mixed {
                if (is_object($entry)) {
                    $library = self::libraryOfItem($libraries, $entry);
                    if ($library !== null) {
                        return self::mediaReference($resources, $library, $entry);
                    }
                    // Not a media of the field's libraries: its id only, never the object
                    $id = Media::idOf(data_get($entry, 'id'));

                    return $id !== null ? ['id' => $id] : null;
                }
                $id = is_array($entry) ? Media::idOf($entry) : null;
                $library = is_array($entry) ? self::libraryOf($libraries, $entry) : null;
                $item = $id !== null && $library !== null ? $lookups->item($library->id(), $id) : null;
                if (! is_array($entry) || $library === null || $item === null) {
                    return $entry;
                }
                $media = self::mediaReference($resources, $library, $item);
                if (isset($entry['transform'])) {
                    $media['transform'] = $entry['transform'];
                }

                return $media;
            };
            $convert = fn (mixed $value): mixed => $field->isMultiple()
                ? (is_array($value) ? array_values(array_map($reference, $value)) : [])
                : $reference($value);

            return self::isLocalizedMedia($field, $value) && is_array($value)
                ? array_map($convert, $value)
                : $convert($value);
        };
        foreach ($blocks as $index => $block) {
            if (is_array($block)) {
                $blocks[$index] = self::mapMedia($this->typeOf($block)?->getFields() ?? [], $block, $references);
            }
        }

        return $blocks;
    }

    /**
     * Turns the media that the page's cast resolved with the edits they keep
     * (`{ "id": <media>, "transform" }`, `Json::media(transform: true)`) into the values Panneau
     * reads (`{ "id", "resource", "transform" }`), so that they keep their transform: Panneau
     * serializes a media item without one. A media that is gone (`{ "id": null }`) is null.
     *
     * @param  list<array<array-key, mixed>>  $blocks
     * @return list<array<array-key, mixed>>
     */
    private function withMediaIds(array $blocks): array
    {
        $resources = app(ResourceRegistry::class);
        $ids = function (Media $field, mixed $value) use ($resources): mixed {
            $libraries = null;
            $entry = function (mixed $entry) use ($field, $resources, &$libraries): mixed {
                if (! is_array($entry) || ! array_key_exists('id', $entry) || ! (is_object($entry['id']) || $entry['id'] === null)) {
                    return $entry;
                }
                if ($entry['id'] === null) {
                    return null;
                }
                $libraries ??= self::librariesOf($resources, $field);
                $library = self::libraryOfItem($libraries, $entry['id']);
                $value = $library !== null
                    ? ['id' => $resources->repository($library)->id($entry['id']), 'resource' => $library->id()]
                    : ['id' => Media::idOf(data_get($entry['id'], 'id'))];
                $transform = MediaTransform::normalize($entry['transform'] ?? null);
                if ($transform !== null) {
                    $value['transform'] = $transform;
                }

                return $value;
            };
            $convert = fn (mixed $value): mixed => $field->isMultiple() && is_array($value) && array_is_list($value)
                ? array_map($entry, $value)
                : $entry($value);

            return self::isLocalizedMedia($field, $value) && is_array($value)
                ? array_map($convert, $value)
                : $convert($value);
        };
        foreach ($blocks as $index => $block) {
            $blocks[$index] = self::mapMedia($this->typeOf($block)?->getFields() ?? [], $block, $ids);
        }

        return $blocks;
    }

    /**
     * Maps the values of the media fields among the fields of a block, and of the repeaters and
     * groups among them, at any depth (#191). A nested `Blocks` field resolves its own media.
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>  $values
     * @param  Closure(Media, mixed): mixed  $map
     * @return array<array-key, mixed>
     */
    private static function mapMedia(array $fields, array $values, Closure $map): array
    {
        foreach ($fields as $field) {
            $name = $field->name();
            if ($field instanceof self || ! isset($values[$name])) {
                continue;
            }
            $value = $values[$name];
            if ($field instanceof Media) {
                $values[$name] = $map($field, $value);
            } elseif ($field instanceof Group && is_array($value)) {
                $values[$name] = self::mapMedia($field->getFields(), $value, $map);
            } elseif ($field instanceof Repeater && is_array($value) && array_is_list($value)) {
                foreach ($value as $index => $item) {
                    if (is_array($item)) {
                        $value[$index] = self::mapMedia(self::itemFields($field, $item), $item, $map);
                    }
                }
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /**
     * The fields of an item of a repeater: its fields, or those of the item's type.
     *
     * @param  array<array-key, mixed>  $item
     * @return list<Field>
     */
    private static function itemFields(Repeater $field, array $item): array
    {
        if ($field->types === null) {
            return $field->fields;
        }
        foreach ($field->types as $type) {
            if ($type->id() === ($item['type'] ?? null)) {
                return $type->getFields();
            }
        }

        return [];
    }

    /**
     * The libraries of a media field, by id.
     *
     * @return array<string, MediaResource>
     */
    private static function librariesOf(ResourceRegistry $resources, Media $field): array
    {
        $libraries = [];
        foreach ($resources->mediaLibraries($field->libraries()) as $library) {
            $libraries[$library->id()] = $library;
        }

        return $libraries;
    }

    /**
     * A reference to a media item of a library, as Panneau gives it for the media fields of an
     * item: its id, its library, its label and its `MediaInfo`.
     *
     * @return array{id: string, resource: string, label?: string, media: array<string, mixed>}
     */
    private static function mediaReference(ResourceRegistry $resources, MediaResource $library, object $item): array
    {
        $reference = ['id' => $resources->repository($library)->id($item), 'resource' => $library->id()];
        $label = $library->mediaLabel($item);
        if ($label !== null) {
            $reference['label'] = $label;
        }
        $reference['media'] = $library->media($item);

        return $reference;
    }

    /**
     * The entries of the serialized value of a media field: one, a list, or those of every
     * locale.
     *
     * @return list<mixed>
     */
    private static function mediaEntries(Media $field, mixed $value): array
    {
        $values = self::isLocalizedMedia($field, $value) && is_array($value) ? array_values($value) : [$value];
        $entries = [];
        foreach ($values as $localized) {
            if ($field->isMultiple()) {
                array_push($entries, ...(is_array($localized) ? array_values($localized) : []));
            } else {
                $entries[] = $localized;
            }
        }

        return $entries;
    }

    /**
     * Whether the value of a media field is keyed by locale.
     */
    private static function isLocalizedMedia(Media $field, mixed $value): bool
    {
        return $field->isLocalized() && is_array($value) && ! array_is_list($value) && ! array_key_exists('id', $value);
    }

    /**
     * The library of a stored value: the `resource` it keeps, among the libraries, or the only
     * one.
     *
     * @param  array<string, MediaResource>  $libraries
     * @param  array<array-key, mixed>  $entry
     */
    private static function libraryOf(array $libraries, array $entry): ?MediaResource
    {
        $named = $entry['resource'] ?? null;
        if (is_string($named)) {
            return $libraries[$named] ?? null;
        }

        return count($libraries) === 1 ? reset($libraries) : null;
    }

    /**
     * The library of a media item, such as a model that a block's data resolved: the first of
     * the libraries whose items are of its class, or the only one.
     *
     * @param  array<string, MediaResource>  $libraries
     */
    private static function libraryOfItem(array $libraries, object $item): ?MediaResource
    {
        foreach ($libraries as $library) {
            $class = $library->itemClass();
            if ($class !== null && $item instanceof $class) {
                return $library;
            }
        }

        return count($libraries) === 1 ? reset($libraries) : null;
    }

    private static function idOf(mixed $value): ?string
    {
        if (is_int($value) || (is_string($value) && $value !== '')) {
            return (string) $value;
        }

        return null;
    }

    /**
     * @param  array<array-key, string|list<string>>  $types
     * @return list<string>
     */
    private static function flatten(array $types): array
    {
        $ids = [];
        foreach ($types as $type) {
            foreach ((array) $type as $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
