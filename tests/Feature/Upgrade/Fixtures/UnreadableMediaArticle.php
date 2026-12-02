<?php

namespace Folklore\Tests\Feature\Upgrade\Fixtures;

use Folklore\Contracts\Eloquent\HasJsonDataRelations;
use Folklore\Eloquent\JsonDataCast;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * A model on `JsonDataCast` whose declarations throw for some rows (`broken`): the other
 * rows can still be read.
 */
class UnreadableMediaArticle extends Model implements HasJsonDataRelations
{
    protected $table = 'upgrade_media_articles';

    public $timestamps = false;

    protected $casts = [
        'data' => JsonDataCast::class,
    ];

    public function getJsonDataRelations($key, $value, $attributes = [])
    {
        if (is_array($value) && isset($value['broken'])) {
            throw new RuntimeException('The declarations of this row are broken.');
        }

        return ['gallery.*' => 'medias'];
    }
}
