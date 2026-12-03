<?php

namespace Folklore\Pages;

use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ListType;
use Folklore\JsonData\Schema\Type;
use Folklore\JsonData\Schema\UnionType;
use Illuminate\Support\Str;

/**
 * A list of blocks in a JSON schema (docs/decisions/0026): the union of the site's block
 * types (`site.blocks.types`), built down to a depth. It is a list for the cast, the rules
 * and the fill, and tells the repositories (`GivesBlockIds`) and `folklore:upgrade` where
 * the blocks of a model are. Made by `Json::blocks()` or `BlockRegistry::listSchema()`.
 *
 * `onlyTypes()` and `exceptTypes()` restrict the types offered at the level of the list, as
 * the `Blocks` field of Panneau does, and `depth()` sets the deepest level. The blocks of a
 * block in the list are not restricted by it: a container type's `blockSchema()` gets them
 * from its `BlockLevel`, and restricts them itself, as the nested `Blocks` field of its
 * Panneau type does.
 */
final class BlocksType extends ListType
{
    /**
     * The types offered, or null for all of them.
     *
     * @var list<string>|null
     */
    private ?array $only = null;

    /**
     * The types not offered.
     *
     * @var list<string>
     */
    private array $except = [];

    private bool $built = false;

    /**
     * @param  int  $level  The level of the blocks of this list, from 1 for a model's list.
     * @param  int  $deepest  The deepest level of blocks, counted from the model's list.
     *
     * @internal
     */
    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly int $level,
        private int $deepest,
    ) {
        parent::__construct(Json::any());
    }

    /**
     * Offers only these types, by id, among those offered already.
     *
     * @param  string|list<string>  ...$types
     */
    public function onlyTypes(string|array ...$types): static
    {
        $types = self::flatten($types);
        $this->only = is_null($this->only) ? $types : array_values(array_intersect($this->only, $types));
        $this->built = false;

        return $this;
    }

    /**
     * Doesn't offer these types, by id.
     *
     * @param  string|list<string>  ...$types
     */
    public function exceptTypes(string|array ...$types): static
    {
        $this->except = array_values(array_unique([...$this->except, ...self::flatten($types)]));
        $this->built = false;

        return $this;
    }

    /**
     * The deepest level of blocks, from 1 for the blocks of this list. It can only lower the
     * depth of `site.blocks.depth`, or of the list above.
     */
    public function depth(int $depth): static
    {
        $this->deepest = min($this->deepest, $this->level - 1 + max(1, $depth));
        $this->built = false;

        return $this;
    }

    /**
     * The levels of blocks the list holds, from 1 for its own blocks.
     *
     * @internal
     */
    public function getDepth(): int
    {
        return max(0, $this->deepest - $this->level + 1);
    }

    /**
     * @internal
     */
    public function getLevel(): int
    {
        return $this->level;
    }

    /**
     * @internal
     */
    public function getDeepest(): int
    {
        return $this->deepest;
    }

    /**
     * The types offered, in the order of `site.blocks.types`: those that `onlyTypes()` and
     * `exceptTypes()` keep, but a type that holds blocks below the depth.
     *
     * @return list<string>
     *
     * @internal
     */
    public function getTypes(): array
    {
        $union = $this->getOf();

        return $union instanceof UnionType ? array_keys($union->getVariants()) : [];
    }

    /**
     * The types that `onlyTypes()` and `exceptTypes()` keep.
     *
     * @return list<string>
     */
    private function kept(): array
    {
        if ($this->level > $this->deepest) {
            return [];
        }

        return array_values(array_filter(
            array_keys($this->registry->types()),
            fn (string $type) => (is_null($this->only) || in_array($type, $this->only, true)) && ! in_array($type, $this->except, true),
        ));
    }

    /**
     * @return list<string>|null
     *
     * @internal
     */
    public function getOnlyTypes(): ?array
    {
        return $this->only;
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function getExceptTypes(): array
    {
        return $this->except;
    }

    /**
     * The union of the types offered, or any value when none is, as below the depth.
     *
     * @internal
     */
    public function getOf(): Type
    {
        if (! $this->built) {
            $types = $this->kept();
            $this->of = (count($types) > 0 ? $this->registry->union($this->level, $this->deepest, $types) : null) ?? Json::any();
            $this->built = true;
        }

        return $this->of;
    }

    /**
     * Gives an id to each block that has none, at every level, and keeps the others': `blk_`
     * and a ULID. The blocks of a block are found where the schema of its type declares them,
     * under any key (`Json::blocks()` or `BlockLevel::blocks()`); those of a block of no
     * known type, under its `blocks` key.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     *
     * @internal
     */
    public function withIds(array $blocks): array
    {
        return $this->identify($blocks, false);
    }

    /**
     * Gives a new id to each block, at every level, as `withIds()` finds them: the blocks of a
     * copy, which never share their ids with the original's (docs/decisions/0027).
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     *
     * @internal
     */
    public function withNewIds(array $blocks): array
    {
        return $this->identify($blocks, true);
    }

    /**
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     */
    private function identify(array $blocks, bool $renew): array
    {
        $union = $this->getOf();
        foreach ($blocks as $index => $block) {
            if (! is_array($block)) {
                continue;
            }
            $id = $block['id'] ?? null;
            if ($renew || (! is_string($id) && ! is_int($id)) || (string) $id === '') {
                unset($block['id']);
                $block = ['id' => 'blk_'.strtolower((string) Str::ulid()), ...$block];
            } else {
                $block['id'] = (string) $id;
            }

            $variant = $union instanceof UnionType ? $union->getVariant($block[$union->getDiscriminator()] ?? null) : null;
            if (! is_null($variant)) {
                foreach (BlockPaths::in($variant) as $path => $list) {
                    $block = BlockPaths::map($block, $path, fn (array $children): array => $list->identify($children, $renew));
                }
            } elseif (is_array($block['blocks'] ?? null)) {
                $block['blocks'] = $this->identify($block['blocks'], $renew);
            }
            $blocks[$index] = $block;
        }

        return $blocks;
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

        return array_values(array_unique($ids));
    }
}
