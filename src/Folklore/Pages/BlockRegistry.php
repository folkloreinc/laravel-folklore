<?php

namespace Folklore\Pages;

use Folklore\Contracts\Entities\Block as BlockContract;
use Folklore\Contracts\Pages\DeclaresBlockSchema;
use Folklore\Entities\Block;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\UnionType;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A set of block types (docs/decisions/0023, 0026): the entity class of each type, which
 * gives the schema of its data. A list of blocks is a list of their union, built down to
 * the set's depth, and read back as entities of their types.
 *
 * The pages' set, `site.pages.blocks`, is the singleton's. The other sets are named in
 * `site.blocks.sets`, each with its `types` and `depth`, and got with `BlockRegistry::of()`:
 * a model declares a list of a set's blocks with `Json::blocks('articles')`.
 */
class BlockRegistry
{
    /**
     * The name of the pages' set, `site.pages.blocks`.
     */
    public const PAGES = 'pages';

    /**
     * The properties of every type, beside its own: written by the union (`type`) and by
     * the pages repository (`id`).
     */
    public const COMMON_PROPERTIES = ['id', 'handle'];

    /**
     * The default deepest level of blocks, as the `Blocks` field of the Panneau plugin.
     */
    public const DEPTH = 3;

    /**
     * The unions of the types, by level and depth.
     *
     * @var array<string, UnionType|null>
     */
    private array $unions = [];

    /**
     * The registries of the other sets, by name.
     *
     * @var array<string, BlockRegistry>
     */
    private array $sets = [];

    public function __construct(
        private readonly Repository $config,
        private readonly string $set = self::PAGES,
    ) {}

    /**
     * The registry of a set: the pages' by default.
     */
    public static function of(?string $set = null): self
    {
        $registry = Container::getInstance()->make(self::class);

        return $registry->set($set ?? self::PAGES);
    }

    /**
     * The registry of another set, `site.blocks.sets.{name}`, or of the pages'.
     */
    public function set(string $name): self
    {
        if ($name === $this->set) {
            return $this;
        }
        if (array_key_exists($name, $this->sets)) {
            return $this->sets[$name];
        }
        if ($name !== self::PAGES && ! is_array($this->config->get('site.blocks.sets.'.$name))) {
            throw new InvalidArgumentException("There is no set of blocks [{$name}] in site.blocks.sets.");
        }

        return $this->sets[$name] = new self($this->config, $name);
    }

    /**
     * The names of the sets: the pages' and those of `site.blocks.sets`.
     *
     * @return list<string>
     */
    public function sets(): array
    {
        $sets = [self::PAGES];
        foreach ((array) $this->config->get('site.blocks.sets', []) as $name => $set) {
            if (is_array($set) && ! in_array((string) $name, $sets, true)) {
                $sets[] = (string) $name;
            }
        }

        return $sets;
    }

    /**
     * The name of this set.
     */
    public function name(): string
    {
        return $this->set;
    }

    /**
     * The config key of this set: `site.pages.blocks`, or `site.blocks.sets.{name}`.
     */
    public function configKey(): string
    {
        return $this->set === self::PAGES ? 'site.pages.blocks' : 'site.blocks.sets.'.$this->set;
    }

    /**
     * The entity class of each type.
     *
     * @return array<string, class-string<BlockContract&DeclaresBlockSchema>>
     */
    public function types(): array
    {
        $key = $this->configKey().'.types';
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
        $depth = $this->config->get($this->configKey().'.depth', self::DEPTH);

        return is_int($depth) && $depth > 0 ? $depth : self::DEPTH;
    }

    /**
     * A list of the blocks of this set, for a JSON schema: a list of the union of its
     * types, down to its depth or to `$depth`, or a list of any value when it has none.
     * `Json::blocks()` calls it.
     */
    public function listSchema(?int $depth = null): BlocksType
    {
        $depth = ! is_null($depth) && $depth > 0 ? $depth : $this->depth();

        return new BlocksType($this->set, $depth, $this->union(1, $depth) ?? Json::any());
    }

    /**
     * The union of the types at a level, from 1 for the blocks of a list, with `id` and
     * `handle` in each; null when no type is offered there. The set's depth by default.
     */
    public function union(int $level = 1, ?int $depth = null): ?UnionType
    {
        $depth ??= $this->depth();
        $key = $level.':'.$depth;
        if (array_key_exists($key, $this->unions)) {
            return $this->unions[$key];
        }

        $variants = [];
        foreach ($this->types() as $type => $class) {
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
        $entity = new $class($block);

        // Its own blocks are of this set
        return $entity instanceof Block ? $entity->withBlockSet($this->set) : $entity;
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
     * Gives an id to each block that has none, at every level: `blk_` and a ULID.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return array<array-key, mixed>
     */
    public function withIds(array $blocks): array
    {
        foreach ($blocks as $index => $block) {
            if (! is_array($block)) {
                continue;
            }
            $id = $block['id'] ?? null;
            if ((! is_string($id) && ! is_int($id)) || (string) $id === '') {
                $block = ['id' => 'blk_'.strtolower((string) Str::ulid()), ...$block];
            } else {
                $block['id'] = (string) $id;
            }
            if (is_array($block['blocks'] ?? null)) {
                $block['blocks'] = $this->withIds($block['blocks']);
            }
            $blocks[$index] = $block;
        }

        return $blocks;
    }
}
