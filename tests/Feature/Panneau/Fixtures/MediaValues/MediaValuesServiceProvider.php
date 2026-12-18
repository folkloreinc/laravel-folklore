<?php

namespace Folklore\Tests\Feature\Panneau\Fixtures\MediaValues;

use Illuminate\Support\ServiceProvider;
use Panneau\Support\Facade as Panneau;

/**
 * The resources of pages with image fields that keep their transform.
 */
class MediaValuesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Panneau::resources([ImagePages::class, RawImagePages::class]);
    }
}
