<?php

namespace Folklore\Tests\Feature\Panneau;

use Cviebrock\EloquentSluggable\ServiceProvider as SluggableServiceProvider;
use Folklore\Contracts\Entities\Page;
use Folklore\Panneau\SearchableEntitiesRepository;
use Folklore\Tests\Feature\Repositories\Fixtures\PagesByUid;
use Panneau\Repositories\RepositoryAdapters;

/**
 * The adapter of Panneau 5 creates a page whose model's public id is its uid, with the
 * package's `Page` entity, and finds it again (docs/decisions/0015).
 */
class PagesByEntityKeyTest extends PanneauTestCase
{
    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), SluggableServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('locale.locales', ['fr', 'en']);
        $app['config']->set('app.fallback_locale', 'fr');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrateMediatheque();
        foreach ([__DIR__.'/../../../src/migrations/2021_01_01_000000_create_pages_table.php', __DIR__.'/../Repositories/Fixtures/pages-migrations'] as $path) {
            $this->artisan('migrate', ['--database' => 'testbench', '--path' => $path, '--realpath' => true]);
        }
    }

    public function test_the_adapter_creates_and_finds_a_page_by_its_entity_key(): void
    {
        $adapter = $this->app->make(RepositoryAdapters::class)->resolve($this->app->make(PagesByUid::class));
        $this->assertInstanceOf(SearchableEntitiesRepository::class, $adapter);

        $created = $adapter->create(['title' => ['fr' => 'À propos', 'en' => 'About']], []);

        $this->assertInstanceOf(Page::class, $created);
        $this->assertStringStartsWith('pag_', $created->id());
        $this->assertSame($created->id(), $adapter->find($created->id(), [])?->id());
    }
}
