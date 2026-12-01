<?php

namespace Folklore\Tests\Feature\Repositories\Fixtures;

use Illuminate\Database\Eloquent\Builder;

/**
 * Notes joined to their workspace, whose table also has `id` and `uid` columns.
 */
class JoinedNotes extends Notes
{
    /**
     * @param  Builder<Note>  $query
     * @param  array<string, mixed>  $params
     * @return Builder<Note>
     */
    protected function buildQueryFromParams($query, $params): Builder
    {
        return parent::buildQueryFromParams($query, $params)
            ->select('notes.*')
            ->leftJoin('workspaces', 'workspaces.name', '=', 'notes.workspace');
    }
}
