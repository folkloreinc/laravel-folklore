<?php

namespace Folklore\Upgrade;

use Folklore\Models\Page;
use Folklore\Pages\BlockPaths;
use Folklore\Pages\BlockRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Throwable;

/**
 * A model whose JSON holds blocks, which `folklore:upgrade` converts from rows of `blocks`
 * (docs/decisions/0023, 0026): the pages model, the models of `site.blocks.models`, and the
 * site's models whose schema has `Json::blocks()`.
 */
final readonly class BlockOwner
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<string, array<string, string>>  $paths  The set of each path, by path within each JSON attribute.
     * @param  bool  $pages  Whether it is the pages model, whose `parent://` references become `page://`.
     */
    public function __construct(
        public string $model,
        public array $paths,
        public bool $pages = false,
    ) {}

    /**
     * The models that hold blocks in a site: the pages model with the pages module on, then
     * those of `site.blocks.models`, then the site's models whose schema declares blocks.
     *
     * @return list<BlockOwner>
     */
    public static function all(Site $site): array
    {
        $owners = [];
        if ($site->config->get('site.modules.pages', false)) {
            $class = Page::pageModel();
            $paths = self::paths($class, $site);
            // The pages' blocks are at `data.blocks`, whatever the site's page model declares
            $paths['data']['blocks'] ??= BlockRegistry::PAGES;
            $owners[$class] = new self($class, $paths, true);
        }

        $classes = array_keys((array) $site->config->get('site.blocks.models', []));
        foreach ([...$classes, ...$site->models()] as $class) {
            // A class of the site may extend one that 2.0 removed: it is tried in a child process first
            if (! is_string($class) || isset($owners[$class]) || ! $site->loads($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }
            $paths = self::paths($class, $site);
            // The blocks' own model: its blocks are converted with their owner's
            if (count($paths) > 0 && (new $class)->getTable() !== 'blocks') {
                $owners[$class] = new self($class, $paths);
            }
        }

        return array_values($owners);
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
     * @return array<string, string> The set of each path.
     */
    public function fullPaths(): array
    {
        $paths = [];
        foreach ($this->paths as $attribute => $found) {
            foreach ($found as $path => $set) {
                $paths[$attribute.'.'.$path] = $set;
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

    /**
     * @param  class-string<Model>  $class
     * @return array<string, array<string, string>>
     */
    private static function paths(string $class, Site $site): array
    {
        try {
            return BlockPaths::of(new $class, $site->config);
        } catch (Throwable) {
            return BlockPaths::declared($class, $site->config);
        }
    }
}
