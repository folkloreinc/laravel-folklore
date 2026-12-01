<?php

namespace Folklore\Tests\Feature\Repositories\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * Articles whose typed query searches through Laravel Scout, as a site's repository on
 * Meilisearch does.
 */
class ScoutArticles extends Articles
{
    protected $searchesWithScout = true;

    protected function newModel(): Model
    {
        return new ScoutArticle;
    }
}
