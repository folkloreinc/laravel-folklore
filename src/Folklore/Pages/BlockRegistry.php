<?php

namespace Folklore\Pages;

use Folklore\Contracts\Entities\Block as BlockContract;
use Folklore\Contracts\Pages\DeclaresBlockSchema;
use Folklore\Entities\Block;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\UnionType;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The block types of the site, `site.blocks.types` (docs/decisions/0023, 0026): the entity
 * class of each type, which gives the schema of its data. A list of blocks, in the JSON of a
 * page or of any model, is a list of their union (`Json::blocks()`), built down to
 * `site.blocks.depth` levels, and read back as entities of their types. A model restricts
 * the types of its lists in its schema (`Json::blocks()->onlyTypes([...])`).
 *
 * `site.pages.blocks`, where alphas of 2.0 declared them, is read while `site.blocks.types`
 * is empty, and is deprecated.
 */
final class BlockRegistry
{
    /**
     * The key of the block types and their depth.
     */
    public const CONFIG = 'site.blocks';

    /**
     * The deprecated key of the block types and their depth, read while `site.blocks.types`
     * is empty.
     *
     * @internal
     */
    public const DEPRECATED_CONFIG = 'site.pages.blocks';

    /**
     * The properties of every type, beside its own: written by the union (`type`) and by
     * the repositories (`id`).
     *
     * @internal
     */
    public const COMMON_PROPERTIES = ['id', 'handle'];

    /**
     * The default deepest level of blocks, as the `Blocks` field of the Panneau plugin.
     */
    public const DEPTH = 3;

    /**
     * The unions of the types, by level, depth and types.
     *
     * @var array<string, UnionType|null>
     */
    private array $unions = [];

    /**
     * @internal
     */
    public function __construct(
        private readonly Repository $config,
    ) {}

    /**
     * The key the types and the depth are read from: `site.blocks`, or the deprecated
     * `site.pages.blocks` when only it has types. When both have types, `site.blocks` wins.
     *
     * @internal
     */
    public static function configKey(Repository $config): string
    {
        $types = $config->get(self::CONFIG.'.types');
        if (is_array($types) && count($types) > 0) {
            return self::CONFIG;
        }
        $deprecated = $config->get(self::DEPRECATED_CONFIG.'.types');

        return is_array($deprecated) && count($deprecated) > 0 ? self::DEPRECATED_CONFIG : self::CONFIG;
    }

    /**
     * The entity class of each type.
     *
     * @return array<string, class-string<BlockContract&DeclaresBlockSchema>>
     */
    public function types(): array
    {
        $key = self::configKey($this->config).'.types';
        $types = [];
        foreach ((array) $this->config->get($key, []) as $type => $class) {
            if (! is_string($class) || ! is_subclass_of($class, BlockContract::class) || ! is_subclass_of($class, DeclaresBlockSchema::class)) {
                throw new InvalidArgumentException("The block type [{$type}] of {$key} is not a block entity class that declares its schema (Folklore\\Entities\\Block).");
            }
            $types[(string) $type] = $class;
        }

        return $types;
    }

    public function depth(): int
    {
        $depth = $this->config->get(self::configKey($this->config).'.depth', self::DEPTH);

        return is_int($depth) && $depth > 0 ? $depth : self::DEPTH;
    }

    /**
     * A list of blocks, for a JSON schema: a list of the union of the types, down to the
     * depth or to `$depth`, or a list of any value when there is none. `Json::blocks()` calls
     * it; restrict its types with `onlyTypes()` and `exceptTypes()`.
     */
    public function listSchema(?int $depth = null): BlocksType
    {
        $list = new BlocksType($this, 1, $this->depth());

        return ! is_null($depth) && $depth > 0 ? $list->depth($depth) : $list;
    }

    /**
     * The union of the types at a level, from 1 for the blocks of a list, with `id` and
     * `handle` in each; null when no type is offered there. The depth of `site.blocks` and
     * all the types by default.
     *
     * @param  list<string>|null  $types  The types offered at this level; those of the blocks of a block are their type's.
     *
     * @internal
     */
    public function union(int $level = 1, ?int $depth = null, ?array $types = null): ?UnionType
    {
        $depth ??= $this->depth();
        $key = $level.':'.$depth.':'.(is_null($types) ? '*' : implode(',', $types));
        if (array_key_exists($key, $this->unions)) {
            return $this->unions[$key];
        }

        $variants = [];
        foreach ($this->types() as $type => $class) {
            if (! is_null($types) && ! in_array($type, $types, true)) {
                continue;
            }
            $blockLevel = new BlockLevel($this, $level, $depth);
            $schema = $class::blockSchema($blockLevel);
            if ($blockLevel->exceeded()) {
                continue;
            }
            $variants[$type] = Json::object([
                'id' => Json::string(),
                'handle' => Json::string()->nullable(),
                ...$schema->getProperties(),
            ])->additional($schema->allowsAdditional());
        }

        return $this->unions[$key] = count($variants) > 0 ? Json::union('type', $variants) : null;
    }

    /**
     * The entity of a block's object: of its type's class, or a `Block`.
     *
     * @param  array<array-key, mixed>  $block
     */
    public function toEntity(array $block): BlockContract
    {
        $type = $block['type'] ?? null;
        $class = is_string($type) ? ($this->types()[$type] ?? Block::class) : Block::class;

        return new $class($block);
    }

    /**
     * The entities of a list of blocks; what isn't a block's object is left out.
     *
     * @return Collection<int, BlockContract>
     */
    public function toEntities(mixed $blocks): Collection
    {
        $entities = [];
        foreach (is_iterable($blocks) ? $blocks : [] as $block) {
            if ($block instanceof BlockContract) {
                $entities[] = $block;
            } elseif (is_array($block)) {
                $entities[] = $this->toEntity($block);
            }
        }

        return collect($entities);
    }

    /**
     * Gives an id to each block that has none, at every level, where the schema of its type
     * declares blocks: `blk_` and a ULID. `BlocksType::withIds()` does it for a restricted list.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     *
     * @internal
     */
    public function withIds(array $blocks): array
    {
        return $this->listSchema()->withIds($blocks);
    }
}
