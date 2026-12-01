<?php

namespace Folklore\Tests\Feature\Repositories\Fixtures;

use Folklore\Models\Page;
use Folklore\Repositories\Pages;

/**
 * The pages repository on a model whose public id is its uid.
 */
class PagesByUid extends Pages
{
    protected function newModel(): Page
    {
        return new PageWithUid;
    }
}
