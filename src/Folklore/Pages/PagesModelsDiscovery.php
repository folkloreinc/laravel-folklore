<?php

namespace Folklore\Pages;

use Folklore\Models\Block;
use Folklore\Models\Page;
use Illuminate\Database\Eloquent\Model;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * The models of the pages module that `json-data:rewrite-references` and
 * `json-data:sync-references` look at, besides the models of app/Models
 * (`JsonReferencesRewriteCommand::discoverUsing()`).
 *
 * A module model is left out when a model of the site extends it on the same table: the
 * site's model reads those rows with its own declarations, and reading them as the
 * module's model, with the module's declarations, would rewrite or sync them wrongly
 * (#133). The site's models are those of app/Models, which the commands discover, and
 * the page model of `site.pages.model`, which is added when it isn't in app/Models. The
 * deprecated `Block` model is only read while its table exists: a site drops it once
 * `folklore:upgrade` has converted its blocks (docs/decisions/0023).
 *
 * @internal
 */
final class PagesModelsDiscovery
{
    public function __construct(
        protected string $directory,
        protected string $namespace = 'App\\Models\\',
    ) {}

    /**
     * @return list<class-string<Model>>
     */
    public function __invoke(): array
    {
        $siteModels = $this->siteModels();
        $pageModel = Page::pageModel();
        $classes = [];

        if ($pageModel !== Page::class && ! in_array($pageModel, $siteModels, true)) {
            $siteModels[] = $pageModel;
            $classes[] = $pageModel;
        }

        foreach ([Page::class, Block::class] as $class) {
            if (! $this->extendedByAny($class, $siteModels) && $this->hasTable($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * The models of the site's directory of models, as the commands discover them.
     *
     * @return list<class-string<Model>>
     */
    protected function siteModels(): array
    {
        if (! is_dir($this->directory)) {
            return [];
        }

        $models = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $relative = substr($file->getPathname(), strlen($this->directory) + 1, -4);
                $class = $this->namespace.str_replace('/', '\\', $relative);
                if (class_exists($class) && is_subclass_of($class, Model::class)) {
                    $models[] = $class;
                }
            }
        }

        return $models;
    }

    /**
     * Whether one of the models extends the class on the same table.
     *
     * @param  class-string<Model>  $class
     * @param  list<class-string<Model>>  $models
     */
    protected function extendedByAny(string $class, array $models): bool
    {
        $table = (new $class)->getTable();
        foreach ($models as $model) {
            if (is_subclass_of($model, $class)
                && (new ReflectionClass($model))->isInstantiable()
                && (new $model)->getTable() === $table) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  class-string<Model>  $class
     */
    protected function hasTable(string $class): bool
    {
        if ($class !== Block::class) {
            return true;
        }

        $model = new $class;

        return $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable());
    }
}
