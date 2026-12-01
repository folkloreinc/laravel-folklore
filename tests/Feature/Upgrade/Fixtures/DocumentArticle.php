<?php

namespace Folklore\Tests\Feature\Upgrade\Fixtures;

use Folklore\Contracts\Eloquent\HasJsonDataRelations;
use Folklore\Eloquent\JsonDataCast;
use Folklore\Mediatheque\Concerns\HasMedias;
use Illuminate\Database\Eloquent\Model;

/**
 * A model on `JsonDataCast` whose column holds a document of an external format, with
 * `media://` strings of its own that resolve inside the document: it declares only the
 * path of its thumbnail, and the cast never touches the rest.
 */
class DocumentArticle extends Model implements HasJsonDataRelations
{
    use HasMedias;

    protected $table = 'upgrade_document_articles';

    public $timestamps = false;

    protected $casts = [
        'data' => JsonDataCast::class,
    ];

    public function getJsonDataRelations($key, $value, $attributes = [])
    {
        return ['thumbnail' => 'medias'];
    }
}
