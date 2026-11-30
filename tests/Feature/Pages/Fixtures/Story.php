<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Illuminate\Database\Eloquent\Model;

/**
 * A model with blocks in `data`, and another JSON attribute, `meta`, without blocks.
 */
class Story extends Model implements HasJsonDataSchema
{
    protected $table = 'block_stories';

    protected $casts = [
        'data' => JsonDataCast::class,
        'meta' => JsonDataCast::class,
    ];

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        return match ($attribute) {
            'data' => Json::object(['blocks' => Json::blocks()])->additional(),
            'meta' => Json::object([])->additional(),
            default => null,
        };
    }
}
