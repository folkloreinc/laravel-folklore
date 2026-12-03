<?php

namespace Folklore\Repositories\Concerns;

use Closure;
use Folklore\Contracts\Entities\Entity;
use Folklore\Contracts\Entities\HasEntityKey;
use Folklore\JsonData\JsonData;
use Folklore\Pages\BlockPaths;
use Folklore\Repositories\Entities;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;
use ReflectionMethod;

/**
 * Implements `Contracts\Repositories\DuplicatesEntities` for a repository that extends the base
 * repository (docs/decisions/0027). The copy of an entity is its model's `replicate()`:
 *
 * - its own attributes, without its key, its entity key (`HasEntityKey`, which the model gives
 *   again when it is created) and its dates;
 * - its JSON data as stored, so its references keep their targets: the cast syncs their
 *   relations for the copy when it is saved, such as the media of `Json::media()`, which the
 *   copy then has under the same handle and in the same order. No media or file is copied;
 * - its blocks, at every level (`BlockPaths`), with new ids: the copy never shares a block
 *   with the original;
 * - the relations it is given: the pivot rows of a `BelongsToMany` or a `MorphToMany` (such as
 *   the media attached by handle outside the JSON data), and the copied children of a
 *   `HasOne`, `HasMany`, `MorphOne` or `MorphMany`, with their own relations after a dot. A
 *   `BelongsTo` needs nothing: it is an attribute.
 *
 * The data given then goes through `saveData()`, as `update()` writes it. Override
 * `prepareDuplicate()` to change what the copy keeps of the entity's state, such as its
 * publication.
 *
 * @phpstan-require-extends Entities
 */
trait DuplicatesEntities
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $relations
     * @param  (Closure(Entity): void)|null  $before
     * @param  (Closure(Entity): void)|null  $after
     */
    public function duplicateEntity(string $id, array $data = [], array $relations = [], ?Closure $before = null, ?Closure $after = null): Entity
    {
        $this->checkDuplicatedRelations($relations);
        $source = $this->findModelById($id);
        if (! $source instanceof Model) {
            throw (new ModelNotFoundException)->setModel($this->newModel()::class, [$id]);
        }

        return $source->getConnection()->transaction(function () use ($source, $data, $relations, $before, $after): Entity {
            $copy = $this->replicateForDuplicate($source);
            if ($before !== null) {
                $before($this->duplicatedEntity($copy));
            }
            $this->saveData($copy, $data);
            if ($copy instanceof HasEntityKey && $copy->getEntityKey() === null) {
                throw new LogicException(sprintf(
                    '%s has no entity key once created: give one when it is created, as for a new entity.',
                    $copy::class,
                ));
            }
            $this->copyDuplicatedRelations($source, $copy, $relations);
            $copy->refresh();
            $entity = $this->duplicatedEntity($copy);
            if ($after !== null) {
                $after($entity);
            }

            return $entity;
        });
    }

    /**
     * @param  list<string>  $relations
     */
    public function checkDuplicatedRelations(array $relations): void
    {
        $this->checkRelationPaths($this->newModel(), $relations);
    }

    /**
     * The copy of a model, not saved yet: `replicate()`, without the entity key, with new ids
     * for the blocks of its JSON data, then `prepareDuplicate()`.
     *
     * @internal
     */
    protected function replicateForDuplicate(Model $source): Model
    {
        $except = [];
        if ($source instanceof HasEntityKey && $source->getEntityKeyName() !== $source->getKeyName()) {
            $except[] = $source->getEntityKeyName();
        }
        $copy = $source->replicate($except);
        foreach (BlockPaths::of($copy) as $attribute => $paths) {
            $stored = JsonData::stored($source, $attribute);
            if ($stored === null) {
                continue;
            }
            foreach ($paths as $path => $list) {
                $stored = BlockPaths::map($stored, $path, fn (array $blocks): array => $list->withNewIds($blocks));
            }
            $copy->setRawAttributes([
                ...$copy->getAttributes(),
                $attribute => json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
        }
        $this->prepareDuplicate($copy, $source);

        return $copy;
    }

    /**
     * Changes what the copy keeps of the entity's state, before it is saved. The copy keeps
     * everything by default: override it to unpublish the copy, or to clear a handle.
     */
    protected function prepareDuplicate(Model $copy, Model $source): void
    {
        //
    }

    /**
     * Copies the relations of a model to its copy: the pivot rows of a `BelongsToMany` that
     * the copy doesn't have yet (the save already synced those of its JSON references), and
     * the children of a `HasOne` or a `HasMany`, with their relations after a dot.
     *
     * @param  list<string>  $relations
     *
     * @internal
     */
    protected function copyDuplicatedRelations(Model $source, Model $copy, array $relations): void
    {
        foreach (self::duplicatedRelationPaths($relations) as $name => $children) {
            $relation = $this->duplicatedRelation($source, $name, $children);
            if ($relation instanceof BelongsToMany) {
                $copyRelation = $this->duplicatedRelation($copy, $name, $children);
                if (! $copyRelation instanceof BelongsToMany) {
                    continue;
                }
                $foreignKey = $relation->getForeignPivotKeyName();
                $copyKey = $copy->getAttribute($relation->getParentKeyName());
                $row = fn (object $row): array => array_map(
                    fn (mixed $value): mixed => is_scalar($value) ? (string) $value : $value,
                    array_diff_key((array) $row, array_flip(['id', $foreignKey, 'created_at', 'updated_at'])),
                );
                $existing = $copyRelation->newPivotQuery()->get()->map($row)->all();
                $rows = [];
                foreach ($relation->newPivotQuery()->get() as $sourceRow) {
                    $values = (array) $sourceRow;
                    $index = array_search($row($sourceRow), $existing, false);
                    if ($index !== false) {
                        // Synced by the save already: each row of the copy matches one row
                        unset($existing[$index]);

                        continue;
                    }
                    // An incrementing id of the pivot table is the copy's own
                    unset($values['id']);
                    $values[$foreignKey] = $copyKey;
                    $rows[] = $values;
                }
                if ($rows !== []) {
                    $relation->newPivotStatement()->insert($rows);
                }
            } elseif ($relation instanceof HasOneOrMany) {
                foreach ($relation->get() as $child) {
                    $childCopy = $child->replicate();
                    $childCopy->setAttribute($relation->getForeignKeyName(), $copy->getAttribute($relation->getLocalKeyName()));
                    $childCopy->save();
                    $this->copyDuplicatedRelations($child, $childCopy, $children);
                }
            }
        }
    }

    /**
     * The entity of the copy.
     */
    private function duplicatedEntity(Model $copy): Entity
    {
        return $this->getEntityFromModel($copy) ?? throw new LogicException(static::class.' made no entity of the copy of a model.');
    }

    /**
     * @param  list<string>  $paths
     */
    private function checkRelationPaths(Model $model, array $paths): void
    {
        foreach (self::duplicatedRelationPaths($paths) as $name => $children) {
            $relation = $this->duplicatedRelation($model, $name, $children);
            if ($relation instanceof HasOneOrMany) {
                $this->checkRelationPaths($relation->getRelated(), $children);
            }
        }
    }

    /**
     * A relation to copy, or why it can't be copied.
     *
     * @param  list<string>  $children
     * @return Relation<*, *, *>
     */
    private function duplicatedRelation(Model $model, string $name, array $children): Relation
    {
        $method = method_exists($model, $name) ? new ReflectionMethod($model, $name) : null;
        $relation = $method !== null && $method->isPublic() && ! $method->isStatic() && $method->getNumberOfRequiredParameters() === 0
            ? $model->{$name}()
            : null;
        if (! $relation instanceof Relation) {
            throw new LogicException(sprintf(
                'The duplication lists "%s", which %s doesn\'t have as a relation: a public method without parameters that returns a relation.',
                $name,
                $model::class,
            ));
        }
        if (! $relation instanceof BelongsToMany && ! $relation instanceof HasOneOrMany && ! $relation instanceof BelongsTo) {
            throw new LogicException(sprintf(
                'The relation "%s" of %s is a %s, which a duplication doesn\'t copy: only BelongsToMany, MorphToMany, HasOne, HasMany, MorphOne and MorphMany are copied.',
                $name,
                $model::class,
                class_basename($relation),
            ));
        }
        if ($children !== [] && ! $relation instanceof HasOneOrMany) {
            throw new LogicException(sprintf(
                'The duplication lists "%s.%s": only the children of a HasOne or a HasMany relation are copied with their relations, and "%s" of %s is a %s.',
                $name,
                $children[0],
                $name,
                $model::class,
                class_basename($relation),
            ));
        }

        return $relation;
    }

    /**
     * The relations of dot paths, with the paths of their children.
     *
     * @param  list<string>  $paths
     * @return array<string, list<string>>
     */
    private static function duplicatedRelationPaths(array $paths): array
    {
        $relations = [];
        foreach ($paths as $path) {
            [$name, $rest] = array_pad(explode('.', $path, 2), 2, null);
            $relations[$name] ??= [];
            if ($rest !== null && $rest !== '') {
                $relations[$name][] = $rest;
            }
        }

        return $relations;
    }
}
