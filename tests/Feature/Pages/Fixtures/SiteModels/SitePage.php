<?php

namespace Folklore\Tests\Feature\Pages\Fixtures\SiteModels;

use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\Models\Page;

/**
 * A site's page model, as a 1.x site upgraded to 2.0 has one: it extends the module's and
 * declares its own data, where `parent` is a string, not a reference (#133).
 */
class SitePage extends Page
{
    protected $table = 'pages';

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        return $attribute === 'data' ? Json::object([
            'title' => Json::string(),
        ])->additional() : null;
    }
}
