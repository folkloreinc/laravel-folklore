<?php

namespace Folklore\Repositories\Concerns;

use Folklore\Pages\BlockPaths;
use Folklore\Pages\BlockRegistry;
use Folklore\Repositories\Entities;
use Illuminate\Database\Eloquent\Model;

/**
 * Gives an id to each block that has none, at every level, before the repository saves its
 * data, as the pages repository does (docs/decisions/0023, 0026): the blocks are at the paths
 * of `BlockPaths` (the model's `Json::blocks()` and `site.blocks.models`). An id already given
 * is kept. The paths are read in the data given to the repository as `JsonData::fill()`
 * takes it, flat (`blocks`, `sections.0.blocks`), and under the attribute's own key
 * (`data.blocks`).
 *
 * Override `blockPaths()` to give the paths yourself.
 *
 * @phpstan-require-extends Entities
 */
trait GivesBlockIds
{
    /**
     * @param  Model  $model
     * @param  mixed  $data
     * @return void
     */
    protected function saveData($model, $data)
    {
        if (is_array($data)) {
            $data = $this->withBlockIds($model, $data);
        }

        parent::saveData($model, $data);
    }

    /**
     * The data with an id on each block of the model's paths.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected function withBlockIds(Model $model, array $data): array
    {
        $registry = BlockRegistry::of();
        $withIds = fn (array $blocks): array => $registry->withIds($blocks);
        foreach ($this->blockPaths($model) as $attribute => $paths) {
            foreach ($paths as $path) {
                $data = BlockPaths::map($data, $path, $withIds);
                if (is_array($data[$attribute] ?? null)) {
                    $data[$attribute] = BlockPaths::map($data[$attribute], $path, $withIds);
                }
            }
        }

        return $data;
    }

    /**
     * The paths of the model's blocks, by JSON attribute.
     *
     * @return array<string, list<string>>
     */
    protected function blockPaths(Model $model): array
    {
        return array_map(fn (array $paths): array => array_keys($paths), BlockPaths::of($model));
    }
}
