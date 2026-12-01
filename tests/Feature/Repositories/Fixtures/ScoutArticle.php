<?php

namespace Folklore\Tests\Feature\Repositories\Fixtures;

use Laravel\Scout\Searchable;

/**
 * An article that Laravel Scout indexes by its title, its slugs and its workspace.
 */
class ScoutArticle extends Article
{
    use Searchable;

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'title' => $this->getAttribute('title'),
            'slug_fr' => $this->getAttribute('slug_fr'),
            'workspace' => $this->getAttribute('workspace'),
        ];
    }
}
