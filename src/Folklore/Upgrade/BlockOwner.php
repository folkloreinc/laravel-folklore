<?php

namespace Folklore\Upgrade;

use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonDataCast;
use Folklore\Models\Page;
use Folklore\Pages\BlockPaths;
use Folklore\Pages\BlockRegistry;
use Folklore\Pages\BlocksType;
use Folklore\Pages\InvalidBlockSchema;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Throwable;

/**
 * A model whose JSON holds blocks, which `folklore:upgrade` converts from rows of `blocks`
 * (docs/decisions/0023, 0026): the pages model, and the site's models whose schema has
 * `Json::blocks()`.
 *
 * @internal
 */
final readonly class BlockOwner
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<string, array<string, BlocksType>>  $paths  The list of blocks of each path, by path within each JSON attribute.
     * @param  bool  $pages  Whether it is the pages model, whose `parent://` references become `page://`.
     */
    public function __construct(
        public string $model,
        public array $paths,
        public bool $pages = false,
    ) {}

    /**
     * The models that hold blocks in a site: the pages model with the pages module on, then
     * the site's models whose schema declares blocks. A schema that can't be read throws.
     *
     * @return list<BlockOwner>
     *
     * @throws InvalidBlockSchema
     */
    public static function all(Site $site): array
    {
        $owners = [];
        if ($site->config->get('site.modules.pages', false)) {
            $class = Page::pageModel();
            $paths = BlockPaths::of(new $class);
            // The pages' blocks are at `data.blocks`, whatever the site's page model declares
            $paths['data']['blocks'] ??= Container::getInstance()->make(BlockRegistry::class)->listSchema();
            $owners[$class] = new self($class, $paths, true);
        }

        foreach ($site->models() as $class) {
            // A class of the site may extend one that 2.0 removed: it is tried in a child process first
            if (isset($owners[$class]) || ! $site->loads($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }
            $paths = BlockPaths::of(new $class);
            // The blocks' own model: its blocks are converted with their owner's
            if (count($paths) > 0 && (new $class)->getTable() !== 'blocks') {
                $owners[$class] = new self($class, $paths);
            }
        }

        return array_values($owners);
    }

    /**
     * The JSON attributes of the site's models whose schema declares blocks, but that aren't
     * cast with `JsonDataCast`, as `Model::$attribute`: the cast would sync none of their
     * relations, so the conversion leaves them out, rather than put blocks there without
     * their media.
     *
     * @return list<string>
     */
    public static function uncast(Site $site): array
    {
        $found = [];
        foreach ($site->models() as $class) {
            if (! $site->loads($class) || ! is_subclass_of($class, HasJsonDataSchema::class)) {
                continue;
            }
            try {
                $model = new $class;
                foreach ($model->getCasts() as $attribute => $cast) {
                    if (is_a(explode(':', $cast)[0], JsonDataCast::class, true)) {
                        continue;
                    }
                    $schema = $model->jsonDataSchema((string) $attribute);
                    if (! is_null($schema) && count(BlockPaths::in($schema)) > 0) {
                        $found[] = "{$class}::\${$attribute}";
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $found;
    }

    /**
     * The model's table, which tells its rows of `blocks_pivot` whatever their morph type.
     */
    public function table(): string
    {
        return (new $this->model)->getTable();
    }

    /**
     * The paths with their attribute: `data.blocks`.
     *
     * @return array<string, BlocksType> The list of blocks of each path.
     */
    public function fullPaths(): array
    {
        $paths = [];
        foreach ($this->paths as $attribute => $found) {
            foreach ($found as $path => $list) {
                $paths[$attribute.'.'.$path] = $list;
            }
        }

        return $paths;
    }

    /**
     * The table of the model of a morph type of `blocks_pivot`, or null when it is no model.
     */
    public static function morphTable(string $type): ?string
    {
        $class = Relation::getMorphedModel($type) ?? $type;
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }
        try {
            return (new $class)->getTable();
        } catch (Throwable) {
            return null;
        }
    }
}
