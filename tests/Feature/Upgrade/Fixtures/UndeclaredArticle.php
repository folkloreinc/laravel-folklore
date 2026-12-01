<?php

namespace Folklore\Tests\Feature\Upgrade\Fixtures;

use Folklore\Eloquent\JsonDataCast;
use Illuminate\Database\Eloquent\Model;

/**
 * A model on `JsonDataCast` that declares no reference path: the cast reads none of the
 * strings of its column as references.
 */
class UndeclaredArticle extends Model
{
    protected $table = 'upgrade_undeclared_articles';

    public $timestamps = false;

    protected $casts = [
        'data' => JsonDataCast::class,
    ];
}
