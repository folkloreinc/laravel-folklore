<?php

namespace Folklore\Tests\Feature\Panneau\Fixtures\MediaValues;

use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\Models\Page;

/**
 * A site's page model whose images keep their edits for this use (`Json::media(transform: true)`):
 * an image, a localized poster and a gallery.
 */
class ImagePage extends Page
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
            'image' => Json::media(transform: true),
            'poster' => Json::media(transform: true)->translatable(),
            'gallery' => Json::list(Json::media(transform: true)),
        ]);
    }
}
