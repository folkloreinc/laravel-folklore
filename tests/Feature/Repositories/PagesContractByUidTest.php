<?php

namespace Folklore\Tests\Feature\Repositories;

use Cviebrock\EloquentSluggable\ServiceProvider as SluggableServiceProvider;
use Folklore\Contracts\Repositories\Entities;
use Folklore\Testing\EntitiesRepositoryContractTests;
use Folklore\Tests\Feature\Repositories\Fixtures\PagesByUid;
use Folklore\Tests\TestCase;

/**
 * The contract test on the pages repository, with the package's `Page` entity, on a model
 * whose public id is its uid (docs/decisions/0015).
 */
class PagesContractByUidTest extends TestCase
{
    use EntitiesRepositoryContractTests;

    protected function getPackageProviders($app)
    {
        return array_merge(parent::getPackageProviders($app), [SluggableServiceProvider::class]);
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
        foreach ([__DIR__.'/../../../src/migrations/2021_01_01_000000_create_pages_table.php', __DIR__.'/Fixtures/pages-migrations'] as $path) {
            $this->artisan('migrate', ['--database' => 'testbench', '--path' => $path, '--realpath' => true]);
        }
    }

    protected function repository(): Entities
    {
        return resolve(PagesByUid::class);
    }

    protected function entityData(): array
    {
        return ['title' => ['fr' => 'À propos', 'en' => 'About']];
    }

    public function test_the_page_entity_is_identified_by_the_entity_key(): void
    {
        $page = $this->repository()->create($this->entityData());

        $this->assertStringStartsWith('pag_', $page->id());
    }
}
