<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\ObjectType;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * A model whose schema throws: its blocks can't be found.
 */
class BrokenSchema extends Model implements HasJsonDataSchema
{
    protected $table = 'block_projects';

    protected $casts = ['data' => JsonDataCast::class];

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        throw new RuntimeException('The schema is broken.');
    }
}
