<?php

namespace Folklore\Tests\Feature\Upgrade\Fixtures;

use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\Mediatheque\Concerns\HasMedias;
use Illuminate\Database\Eloquent\Model;

/**
 * A model whose schema declares a cover and blocks of the site's types: the references
 * of its blocks are declared in the union of their types.
 */
class BlocksArticle extends Model implements HasJsonDataSchema
{
    use HasMedias;

    protected $table = 'upgrade_blocks_articles';

    public $timestamps = false;

    protected $casts = [
        'data' => JsonDataCast::class,
    ];

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        return $attribute === 'data' ? Json::object([
            'cover' => Json::media(),
            'blocks' => Json::blocks(),
        ]) : null;
    }
}
