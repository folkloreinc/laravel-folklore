<?php

namespace Folklore\Tests\Feature\Panneau\Fixtures\Duplication;

use Folklore\Tests\Feature\Panneau\Fixtures\Site\Pages;
use Panneau\Resources\Duplication;

/**
 * The pages of a site that opts in to the duplicate of Panneau, with the media attached to
 * a page outside its data.
 */
class DuplicablePages extends Pages
{
    public function id(): string
    {
        return 'duplicable-pages';
    }

    public function duplication(): ?Duplication
    {
        return Duplication::make()->relations(['medias']);
    }
}
