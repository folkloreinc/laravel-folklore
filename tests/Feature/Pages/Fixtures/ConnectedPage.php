<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\Models\Page;

/**
 * A page model on a connection of its own, other than the default one.
 */
class ConnectedPage extends Page
{
    protected $table = 'pages';

    public static ?string $connectionName = null;

    public function getConnectionName()
    {
        return self::$connectionName ?? parent::getConnectionName();
    }
}
