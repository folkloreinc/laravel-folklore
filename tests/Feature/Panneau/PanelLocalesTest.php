<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Panneau\AdminLocales;
use Folklore\Panneau\Fields\PageSlug;
use Folklore\Panneau\Resources\Concerns\EditsFields;
use Panneau\Panels\Panels;

/**
 * The panneau module reads the locales of the current panel, which a panel other than the
 * default one may replace, not `panneau.locales` (#219). Panels are in laravel-panneau since
 * 5.0.0-alpha.33: on an older release, the module reads `panneau.locales`, and the assertions
 * in another panel are skipped.
 */
class PanelLocalesTest extends PanneauTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('panneau.panels.stats', ['path' => 'stats', 'locales' => ['en', 'de']]);
    }

    /**
     * @return list<string>
     */
    private function inStats(\Closure $callback): mixed
    {
        if (! class_exists(Panels::class)) {
            $this->markTestSkipped('Panels are in laravel-panneau since 5.0.0-alpha.33.');
        }

        return $this->app->make(Panels::class)->using('stats', fn () => $callback());
    }

    public function test_the_admin_locales_are_those_of_the_current_panel(): void
    {
        $this->assertSame(['fr', 'en'], AdminLocales::current());
        $this->assertSame(['en', 'de'], $this->inStats(fn () => AdminLocales::current()));
    }

    public function test_a_resource_reads_its_localized_values_in_the_locales_of_the_current_panel(): void
    {
        $resource = new class
        {
            use EditsFields;

            /**
             * @return array<string, mixed>
             */
            public function title(object $item): array
            {
                return self::localized(fn (object $item, string $locale): string => $locale.':'.$item->id)($item);
            }
        };
        $item = (object) ['id' => 1];

        $this->assertSame(['fr' => 'fr:1', 'en' => 'en:1'], $resource->title($item));
        $this->assertSame(['en' => 'en:1', 'de' => 'de:1'], $this->inStats(fn () => $resource->title($item)));
    }

    public function test_the_slugs_of_a_page_are_in_the_locales_of_the_current_panel(): void
    {
        $page = new class
        {
            public function slug(string $locale): string
            {
                return 'slug-'.$locale;
            }
        };
        $field = PageSlug::make('slug');

        $this->assertSame(['fr' => 'slug-fr', 'en' => 'slug-en'], $field->resolve($page));
        $this->assertSame(['en' => 'slug-en', 'de' => 'slug-de'], $this->inStats(fn () => $field->resolve($page)));
    }
}
