<?php

namespace Folklore\Entities\Concerns;

use Folklore\Contracts\Entities\HasEntityKey;
use Illuminate\Database\Eloquent\Model;

/**
 * The id of an entity backed by a model: the model's entity key, the value its repository
 * finds by (docs/decisions/0015).
 *
 * @internal
 */
trait IdentifiedByEntityKey
{
    /**
     * The model's entity key (`HasEntityKey`), or its key when it doesn't implement the
     * contract. An empty string when the model has none yet.
     */
    protected static function entityKeyOf(Model $model): string
    {
        $id = $model instanceof HasEntityKey ? $model->getEntityKey() : $model->getKey();

        return is_scalar($id) ? (string) $id : '';
    }
}
