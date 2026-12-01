<?php

namespace Folklore\Contracts\Repositories;

use Closure;
use Folklore\Contracts\Entities\Entity;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * A repository that copies its entities (docs/decisions/0027). The Panneau plugin's adapter
 * duplicates the items of a resource that opts in (`Resource::duplication()`) with it.
 *
 * `Repositories\Concerns\DuplicatesEntities` implements it for the base repository.
 *
 * @template TEntity of Entity = Entity
 */
interface DuplicatesEntities
{
    /**
     * Copies the entity `$id`, found within the repository's query context, and returns the
     * copy. The copy has the entity's own values and its JSON data, with new ids for its
     * blocks, then `$data`, written as `update()` writes it, and the relations of
     * `$relations`. `$before` receives the copy before it is saved, `$after` once it is and
     * its relations are copied: all of it runs in one transaction.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $relations  Relations of the model to copy, with dot paths for the
     *                                   relations of copied children (`sections.medias`).
     * @param  (Closure(TEntity): void)|null  $before
     * @param  (Closure(TEntity): void)|null  $after
     * @return TEntity
     *
     * @throws ModelNotFoundException When there is no entity `$id`.
     * @throws UniqueConstraintViolationException When a unique value of the copy is taken.
     */
    public function duplicateEntity(string $id, array $data = [], array $relations = [], ?Closure $before = null, ?Closure $after = null): Entity;

    /**
     * Throws when the repository can't copy one of these relations.
     *
     * @param  list<string>  $relations
     *
     * @throws LogicException
     */
    public function checkDuplicatedRelations(array $relations): void;
}
