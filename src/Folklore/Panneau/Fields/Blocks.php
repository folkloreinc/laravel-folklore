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
use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Forms\RuleSet;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;
use Panneau\Media\MediaTransform;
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
     * The types the field offers, once resolved (`blockTypes()`). Null: not yet.
     *
     * @var list<BlockType>|null
     */
    private ?array $resolvedTypes = null;

    /**
     * The types last given to Panneau's repeater.
     *
     * @var list<BlockType>|null
     */
    private ?array $syncedTypes = null;

    /**
     * The types of the field, instead of the registry's.
     *
     * @param  list<BlockType>  $types
     */
    public function types(array $types): static
    {
        $this->givenTypes = $types;
        $this->resolvedTypes = null;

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
        $this->resolvedTypes = null;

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
        $this->resolvedTypes = null;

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
        $this->resolvedTypes = null;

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
        if ($this->resolvedTypes !== null) {
            return $this->resolvedTypes;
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

        return $this->resolvedTypes = $types;
    }

    /**
     * Gives Panneau's repeater the types of `blockTypes()`, as a subclass may override it: the
     * repeater reads them for its definition, its rules and its field sets.
     */
    private function syncTypes(): void
    {
        $types = $this->blockTypes();
        if ($types !== $this->syncedTypes) {
            parent::types($types);
            $this->syncedTypes = $types;
        }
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
        $nested->resolvedTypes = null;
        $nested->syncedTypes = null;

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

    public function fieldSets(): array
    {
        $this->syncTypes();

        return parent::fieldSets();
    }

    /**
     * Each block of a value, with the fields of its type, from Folklore's block entities or
     * models as from arrays. A block keeps its `id` and its `type`, which aren't fields, in
     * every value that the traversal rebuilds: the serialized blocks, and those of a save.
     * The media that a page's cast resolved with their edits are first given as Panneau reads
     * them (`withMediaIds()`).
     *
     * @return list<FieldLevel>
     */
    public function levels(mixed $value): iterable
    {
        $blocks = $this->blocksOf($value);
        if ($blocks === null) {
            return [];
        }

        $levels = [];
        foreach ($this->withMediaIds($blocks) as $index => $block) {
            $id = self::idOf($block['id'] ?? null);
            $keeps = ['type' => $block['type'] ?? null];
            $levels[] = new FieldLevel(
                $this->typeOf($block)?->getFields() ?? [],
                $block,
                $index,
                $id !== null ? ['id' => $id, ...$keeps] : $keeps,
            );
        }

        return $levels;
    }

    protected function typeDefinition(): array
    {
        $this->syncTypes();

        return parent::typeDefinition();
    }

    protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
    {
        $this->syncTypes();
        parent::collectNestedRules($rules, $path, $value, $context);
        $rules->add($path.'.*.id', ['nullable', 'string']);
    }

    /**
     * Keeps the declared values of each block, and the id it was sent with when an item is
     * updated (the `id` its level keeps): `prepareValue()`, which knows where the field is, then
     * keeps the ids of the item's blocks only. Without an item, on a create or in the values of
     * an action, no block has an id.
     */
    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        if ($context->item !== null || ! is_array($value)) {
            return $value;
        }

        return array_map(fn (mixed $block): mixed => is_array($block) ? array_diff_key($block, ['id' => true]) : $block, $value);
    }

    /**
     * Keeps the id of a block when it is one of the blocks that the item has where the field is,
     * and no other block of the save has it; the other blocks lose theirs.
     *
     * The outermost field finds the ids at its path, where a group or a repeater put it
     * (`sections.0.blocks`): the blocks of every block of a repeater (`sections.*.blocks`), and
     * the blocks of those blocks. The traversal prepares a value after the values it holds, so
     * the outermost field keeps the ids of its blocks and of their blocks, the blocks of a block
     * first. The ids that are kept are shared by every `Blocks` field of the save.
     */
    protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
    {
        if ($this->parentField !== null || ! is_array($value)) {
            return $value;
        }
        $this->blockTypes();
        $allowed = $context->item !== null ? $this->idsOfItem($context->item, $path, $context) : [];

        return $this->keepIds($value, $allowed, $context->shared(self::class.':kept', fn (): ArrayObject => new ArrayObject));
    }

    public function prepareAbsent(string $path, SaveContext $context): void
    {
        $this->syncTypes();
        parent::prepareAbsent($path, $context);
    }

    /**
     * Keeps the id of each block that the item has, and that no other block of the save kept:
     * the blocks of a block first.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  array<string, true>  $allowed
     * @param  ArrayObject<string, true>  $kept
     * @return array<array-key, mixed>
     */
    private function keepIds(array $blocks, array $allowed, ArrayObject $kept): array
    {
        foreach ($blocks as $index => $block) {
            if (! is_array($block)) {
                continue;
            }
            foreach ($this->typeOf($block)?->getFields() ?? [] as $field) {
                if ($field instanceof self && is_array($block[$field->name()] ?? null)) {
                    $block[$field->name()] = $field->keepIds($block[$field->name()], $allowed, $kept);
                }
            }
            if (array_key_exists('id', $block)) {
                $id = self::idOf($block['id']);
                if ($id === null || ! isset($allowed[$id]) || isset($kept[$id])) {
                    unset($block['id']);
                } else {
                    $kept[$id] = true;
                }
            }
            $blocks[$index] = $block;
        }

        return $blocks;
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
                foreach ($field->levels($value) as $level) {
                    if ($level->index !== null && is_array($level->values)) {
                        $value[$level->index] = self::mapMedia($level->fields, $level->values, $map);
                    }
                }
                $values[$name] = $value;
            }
        }

        return $values;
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
     * Whether the value of a media field is keyed by locale.
     */
    private static function isLocalizedMedia(Media $field, mixed $value): bool
    {
        return $field->isLocalized() && is_array($value) && ! array_is_list($value) && ! array_key_exists('id', $value);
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
