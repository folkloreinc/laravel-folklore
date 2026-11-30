<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Illuminate\Database\Eloquent\Model;

/**
 * A model of a 1.1 site, with the open schema it gets before the conversion: only the list
 * of blocks in each of its sections, the rest of its data kept as it is.
 */
class Project extends Model implements HasJsonDataSchema
{
    protected $table = 'block_projects';

    protected $casts = [
        'data' => JsonDataCast::class,
    ];

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        return $attribute === 'data' ? Json::object([
            'sections' => Json::list(Json::object([
                'blocks' => Json::blocks()->onlyTypes('quote'),
            ])->additional()),
        ])->additional() : null;
    }
}
