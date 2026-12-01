<?php

namespace Folklore\Tests\Feature\Repositories\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * Notes whose typed query searches through Laravel Scout.
 */
class SearchableNotes extends Notes
{
    protected $searchesWithScout = true;

    public function withSearchKeysLimit(int $limit): static
    {
        $repository = clone $this;
        $repository->searchKeysLimit = $limit;

        return $repository;
    }

    protected function newModel(): Model
    {
        return new SearchableNote;
    }
}
