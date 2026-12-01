<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\Models\Page;

/**
 * A site's page model, set as `site.pages.model`: it adds a subtitle to the module's data,
 * and closes the root.
 */
class ClosedPage extends Page
{
    protected $table = 'pages';

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        $schema = parent::jsonDataSchema($attribute);
        if (is_null($schema)) {
            return null;
        }

        return Json::object([
            ...$schema->getProperties(),
            'subtitle' => Json::string()->translatable(),
        ])->additional(false);
    }
}
