<?php

namespace Folklore\Tests\Feature\Auth\Fixtures;

/**
 * A users repository whose queries join a table that has an `id` and an `email` column too.
 */
class JoinedWorkspaceUsers extends WorkspaceUsers
{
    protected function buildQueryFromParams($query, $params)
    {
        $query = parent::buildQueryFromParams($query, $params);
        $query->select('users.*')->leftJoin('workspaces', 'workspaces.name', '=', 'users.workspace');

        return $query;
    }
}
