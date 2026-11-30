<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Illuminate\Database\Eloquent\Model;

/**
 * A model whose schema declares blocks on an attribute that isn't cast with `JsonDataCast`:
 * the cast would sync none of its relations.
 */
class UncastArticle extends Model implements HasJsonDataSchema
{
    protected $table = 'block_articles';

    protected $casts = [
        'data' => 'array',
    ];

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        return $attribute === 'data' ? Json::object(['blocks' => Json::blocks()])->additional() : null;
    }
}
