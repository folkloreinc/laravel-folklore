<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\Contracts\Entities\ToEntity;
use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\Mediatheque\Concerns\HasMedias;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A model other than pages whose schema declares blocks, restricted to quotes and stacks,
 * two levels deep: at `data.blocks`, and in each of its sections, at `data.sections.*.blocks`.
 */
class Article extends Model implements HasJsonDataSchema, ToEntity
{
    use HasMedias, SoftDeletes;

    protected $table = 'block_articles';

    protected $fillable = ['handle'];

    protected $casts = [
        'data' => JsonDataCast::class,
    ];

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        return $attribute === 'data' ? Json::object([
            'title' => Json::string(),
            'blocks' => Json::blocks()->onlyTypes('quote', 'stack')->depth(2),
            'sections' => Json::list(Json::object([
                'title' => Json::string(),
                'blocks' => Json::blocks()->onlyTypes(['quote', 'stack'])->depth(2),
            ])),
        ]) : null;
    }

    public function toEntity(): ArticleEntity
    {
        return new ArticleEntity($this);
    }
}
