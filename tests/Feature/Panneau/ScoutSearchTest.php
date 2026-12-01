<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Tests\Feature\Panneau\Fixtures\ConformanceSeeder;
use Folklore\Tests\Feature\Panneau\Fixtures\ConformanceServiceProvider;
use Folklore\Tests\Feature\Repositories\Fixtures\ArticlesContract;
use Folklore\Tests\Feature\Repositories\Fixtures\ScoutArticles;
use Laravel\Scout\ScoutServiceProvider;

/**
 * Panneau's search on a resource whose repository searches through Laravel Scout: the
 * adapter gives the term to the typed query, which takes the engine's hits within the
 * resource's scope. The engine indexes the slugs, which the repository's `search` param
 * doesn't look at.
 */
class ScoutSearchTest extends PanneauTestCase
{
    private const PATH = '/panneau/api/resources/articles';

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), ScoutServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('scout.driver', 'collection');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(ArticlesContract::class, ScoutArticles::class);
        $this->seed(ConformanceSeeder::class);
        $this->withToken(ConformanceServiceProvider::TOKEN);
    }

    public function test_the_list_is_searched_through_the_engine()
    {
        $this->getJson(self::PATH.'?q=article-2')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.title', 'Second article');
    }

    public function test_the_search_is_sorted_and_paginated_within_the_scope()
    {
        $this->getJson(self::PATH.'?q=article&sort=-title&perPage=2')->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.title', 'Third article')
            ->assertJsonPath('data.1.title', 'Second article');
        // The engine finds the article of another workspace, which the scope leaves out
        $this->getJson(self::PATH.'?q=urbania')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
