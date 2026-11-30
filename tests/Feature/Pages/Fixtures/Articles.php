<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\Repositories\Concerns\GivesBlockIds;
use Folklore\Repositories\Entities;
use Illuminate\Database\Eloquent\Model;

/**
 * The repository of articles, which gives ids to their blocks.
 *
 * @extends Entities<Article, ArticleEntity>
 */
class Articles extends Entities
{
    use GivesBlockIds;

    protected function newModel(): Model
    {
        return new Article;
    }
}
