<?php

namespace Folklore\Tests\Feature\Pages;

use Cviebrock\EloquentSluggable\ServiceProvider as SluggableServiceProvider;
use Folklore\Contracts\Repositories\Pages;
use Folklore\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Without laravel-locale, the pages module takes the site's locales (`site.locales`) for the
 * slug columns and the slugs of pages.
 */
class PagesWithoutLaravelLocaleTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return array_merge(parent::getPackageProviders($app), [SluggableServiceProvider::class]);
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('locale', null);
        $app['config']->set('site.locales', ['fr', 'de']);
        $app['config']->set('app.fallback_locale', 'fr');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrateMediatheque();
        $this->artisan('migrate', [
            '--database' => 'testbench',
            '--path' => __DIR__.'/../../../src/migrations/2021_01_01_000000_create_pages_table.php',
            '--realpath' => true,
        ]);
    }

    public function test_the_slugs_are_in_the_locales_of_the_site()
    {
        $this->assertNull(config('locale.locales'));
        $this->assertTrue(Schema::hasColumns('pages', ['slug_fr', 'slug_de']));

        $page = $this->app->make(Pages::class)->create(['title' => ['fr' => 'À propos', 'de' => 'Über uns']]);

        $row = DB::table('pages')->where('id', $page->id())->first();
        $this->assertSame('a-propos', $row?->slug_fr);
        $this->assertSame('ueber-uns', $row?->slug_de);
    }
}
