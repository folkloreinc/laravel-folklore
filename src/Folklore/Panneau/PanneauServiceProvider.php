<?php

namespace Folklore\Panneau;

use Folklore\Contracts\Repositories\QueriesEntities;
use Folklore\Contracts\Repositories\SearchesEntities;
use Folklore\Entities\ImageSize;
use Folklore\Panneau\Auth\AuthDefaults;
use Illuminate\Support\ServiceProvider;
use Panneau\Contracts\MediaValueReader as MediaValueReaderContract;
use Panneau\Repositories\RepositoryAdapters;

/**
 * The panneau module: the Panneau 5 plugin, registered by the package's service provider
 * when `site.modules.panneau` is on (docs/decisions/0018).
 *
 * @internal
 */
final class PanneauServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BlockTypes::class);

        // When Panneau first needs its adapters, so that a site's own adapters, registered
        // after, take precedence
        $this->callAfterResolving(RepositoryAdapters::class, function (RepositoryAdapters $adapters): void {
            $adapters->register(QueriesEntities::class, EntitiesRepository::class);
            // Registered after, so it wins for the repositories that search
            $adapters->register(SearchesEntities::class, SearchableEntitiesRepository::class);
        });

        // Folklore's entities in the values of media fields, with the transform of an `Image`
        // (docs/decisions/0029), so that no resource converts them in its `toItem()`
        $this->app->extend(
            MediaValueReaderContract::class,
            fn (MediaValueReaderContract $reader): MediaValueReaderContract => new MediaValueReader($reader),
        );
    }

    public function boot(): void
    {
        // The labels of the standard resources, block types and roles: `folklore::panneau.*`
        $this->loadTranslationsFrom(__DIR__.'/../../lang', 'folklore');

        // The 1.x URLs of image sizes render none of the edits of Panneau's image editor
        // (docs/decisions/0029): its media and image fields have no editor, unless a field
        // calls `transforms(true)`. Read by the laravel-panneau that has `panneau.media.transforms`.
        if (ImageSize::usesLegacyUrls()) {
            config(['panneau.media.transforms' => false]);
        }

        // The users of the `repository` provider in the admin (`panneau.auth`), once every
        // provider has booted, so that the guard of a site's own provider is read
        $this->app->booted(function (): void {
            $this->app->make(AuthDefaults::class)->apply();
        });
    }
}
