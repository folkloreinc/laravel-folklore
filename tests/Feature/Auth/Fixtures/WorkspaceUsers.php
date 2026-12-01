<?php

namespace Folklore\Tests\Feature\Auth\Fixtures;

use Folklore\Repositories\Users;

/**
 * A users repository scoped by a `workspace` column, as a multi-tenant site's.
 */
class WorkspaceUsers extends Users
{
    protected $queryColumns = ['workspace'];
}
