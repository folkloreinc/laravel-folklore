<?php

namespace Folklore\Tests\Feature\Repositories\Fixtures;

use Laravel\Scout\Searchable;

/**
 * A note that Laravel Scout indexes by its title, found by its uid.
 */
class SearchableNote extends NoteWithUid
{
    use Searchable;

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return ['title' => $this->getAttribute('title')];
    }
}
