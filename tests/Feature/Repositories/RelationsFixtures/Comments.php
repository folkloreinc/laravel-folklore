<?php

namespace Folklore\Tests\Feature\Repositories\RelationsFixtures;

use Folklore\Repositories\Entities;
use Folklore\Support\Concerns\QueriesRelations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Comments, filtered by their note with `QueriesRelations`: `note` and `note_id` compare the
 * foreign key, `in_note` queries the relation.
 *
 * @extends Entities<Comment, CommentEntity>
 */
class Comments extends Entities
{
    use QueriesRelations;

    protected function newModel(): Model
    {
        return new Comment;
    }

    /**
     * @param  Builder<Comment>  $query
     * @param  array<string, mixed>  $params
     * @return Builder<Comment>
     */
    protected function buildQueryFromParams($query, $params): Builder
    {
        $query = parent::buildQueryFromParams($query, $params);
        $query = $this->buildQueryFromBelongsToParams($query, $params, ['note']);

        return $this->buildQueryFromRelationsParams($query, $params, ['in_note' => 'note']);
    }
}
