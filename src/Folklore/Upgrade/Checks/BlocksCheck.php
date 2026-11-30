<?php

namespace Folklore\Upgrade\Checks;

use Folklore\Pages\BlockRegistry;
use Folklore\Upgrade\BlocksInventory;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\Site;
use Illuminate\Database\Connection;
use Throwable;

/**
 * The blocks of a 1.1 site, rows of `blocks` linked through `blocks_pivot`: 2.0 stores them
 * in the JSON of the records that hold them (decisions/0009, 0023, 0026), and
 * `folklore:upgrade` converts those of the pages and of the models that declare blocks.
 * It details what the conversion covers and what it can't: the rows of `blocks_pivot` by
 * owner type, the orphans, the broken references, the shared blocks, the depth and the types.
 */
class BlocksCheck implements Check
{
    public const KEEP_TABLES = 'Keep `blocks` and `blocks_pivot` until every model that holds blocks is converted, on every database.';

    public function title(): string
    {
        return 'Block data';
    }

    public function check(Site $site): iterable
    {
        try {
            $connection = $site->db->connection();
            if (! $connection instanceof Connection || ! $connection->getSchemaBuilder()->hasTable('blocks_pivot')) {
                return;
            }
            $links = $connection->table('blocks_pivot')->count();
            $inventory = BlocksInventory::read($site, $connection);
        } catch (Throwable $e) {
            yield Finding::info('The database could not be read for `blocks` and `blocks_pivot`: '.$e->getMessage());

            return;
        }

        if (is_null($inventory)) {
            if ($links > 0) {
                yield Finding::todo(
                    "`blocks_pivot` links {$links} blocks to pages and blocks, and there is no `blocks` table: 2.0 stores the blocks in the JSON of their records.",
                    self::KEEP_TABLES,
                );
            }

            return;
        }

        if ($inventory->droppable()) {
            yield Finding::info($links === 0
                ? '`blocks_pivot` is empty and no JSON references `blocks`: no block data to convert. `blocks` and `blocks_pivot` can be dropped.'
                : 'The blocks are converted: no JSON references `blocks`, and the blocks of `blocks_pivot` are in the JSON of their owners. Once it is so on every database, `blocks` and `blocks_pivot` can be dropped.');

            return;
        }

        yield from $this->pivot($inventory, $links);
        yield from $this->uncovered($inventory);
        yield from $this->broken($inventory);
        yield from $this->shared($inventory);
        yield from $this->depths($site, $inventory);
        yield from $this->types($site, $inventory);

        $orphans = $inventory->orphans();
        if (count($orphans) > 0) {
            yield Finding::info(
                count($orphans).' rows of `blocks` have no row in `blocks_pivot` and no reference in the JSON read: they are lost when `blocks` is dropped.',
                null,
                array_map(fn (int $id) => "block://{$id}", array_slice($orphans, 0, BlocksInventory::SAMPLE)),
            );
        }

        if (count($inventory->morphRows) > 0) {
            yield Finding::todo(
                'Other tables link rows to blocks: they are not moved to the blocks\' owners.',
                'The media of `medias_pivot` that a block\'s data references are synced to its owner by the conversion. Move the others to the owner, through a relation of its model, before dropping `blocks`.',
                array_map(fn (string $column, int $count) => "{$column}: {$count} rows", array_keys($inventory->morphRows), $inventory->morphRows),
            );
        }
    }

    /**
     * @return iterable<Finding>
     */
    protected function pivot(BlocksInventory $inventory, int $links): iterable
    {
        $locations = [];
        $uncovered = [];
        foreach ($inventory->pivot as $type => $owner) {
            $what = $owner['table'] === 'blocks' ? 'nested blocks, converted with their owner' : ($owner['covered'] ? 'converted' : 'NOT converted: the model declares no blocks');
            $locations[] = sprintf('%s: %d rows, %d owners (%s)', $type, $owner['rows'], $owner['owners'], $what);
            if (! $owner['covered']) {
                $uncovered[] = $type;
            }
        }

        if ($links > 0) {
            yield Finding::todo(
                "`blocks_pivot` links {$links} blocks to ".count($inventory->pivot).' owner types: 2.0 stores the blocks in the JSON of their records.',
                '`folklore:upgrade` converts the blocks of the pages, and of the models that declare them in `site.blocks.models` or with `Json::blocks()` (decisions/0026). '.self::KEEP_TABLES,
                $locations,
            );
        }
        if (count($uncovered) > 0) {
            yield Finding::todo(
                'Rows of `blocks_pivot` belong to models that declare no blocks: `folklore:upgrade` doesn\'t convert them.',
                'Declare the paths of their blocks in `site.blocks.models` (`App\\Models\\Article::class => [\'data.blocks\']`), or `Json::blocks()` in their schema. '.self::KEEP_TABLES,
                $uncovered,
            );
        }
    }

    /**
     * @return iterable<Finding>
     */
    protected function uncovered(BlocksInventory $inventory): iterable
    {
        if (count($inventory->uncovered) === 0) {
            return;
        }

        yield Finding::todo(
            'JSON references blocks outside the paths that `folklore:upgrade` converts.',
            'Declare these paths in `site.blocks.models`, with a `*` for the items of a list (`data.sections.*.blocks`). '.self::KEEP_TABLES,
            array_map(fn (string $where, int $count) => "{$where}: {$count} references", array_keys($inventory->uncovered), $inventory->uncovered),
        );
    }

    /**
     * @return iterable<Finding>
     */
    protected function broken(BlocksInventory $inventory): iterable
    {
        $references = $inventory->brokenReferences();
        if (count($references) > 0) {
            yield Finding::todo(
                count($references).' references to rows of `blocks` that don\'t exist: the conversion leaves them out.',
                null,
                array_slice($references, 0, BlocksInventory::SAMPLE),
            );
        }

        $rows = [];
        foreach ($inventory->pivot as $type => $owner) {
            if ($owner['missingOwners'] > 0) {
                $rows[] = "{$type}: {$owner['missingOwners']} owners that don't exist";
            }
            if ($owner['missingBlocks'] > 0) {
                $rows[] = "{$type}: {$owner['missingBlocks']} rows to blocks that don't exist";
            }
            if (is_null($owner['table'])) {
                $rows[] = "{$type}: not a model";
            }
        }
        if (count($rows) > 0) {
            yield Finding::info('Rows of `blocks_pivot` link an owner or a block that doesn\'t exist: they are left out.', null, $rows);
        }
    }

    /**
     * @return iterable<Finding>
     */
    protected function shared(BlocksInventory $inventory): iterable
    {
        $byReferences = $inventory->sharedByReferences();
        $byPivot = $inventory->sharedByPivot();
        if (count($byReferences) > 0) {
            $locations = [];
            foreach (array_slice($byReferences, 0, BlocksInventory::SAMPLE, true) as $id => $found) {
                $locations[] = "block://{$id}: ".implode(', ', array_slice($found, 0, 5)).(count($found) > 5 ? ', …' : '');
            }
            yield Finding::breaking(
                count($byReferences).' blocks are referenced more than once in the JSON: converting them copies each one into every record that references it, with the same id.',
                'Give each record its own block before converting, or convert with `folklore:upgrade --copy-shared-blocks`.',
                $locations,
            );
        }

        $pivotOnly = array_diff_key($byPivot, $byReferences);
        if (count($pivotOnly) > 0) {
            $locations = [];
            foreach (array_slice($pivotOnly, 0, BlocksInventory::SAMPLE, true) as $id => $owners) {
                $locations[] = "block://{$id}: ".implode(', ', array_slice($owners, 0, 5)).(count($owners) > 5 ? ', …' : '');
            }
            yield Finding::todo(
                count($pivotOnly).' blocks have more than one owner in `blocks_pivot`, but not in the JSON: the conversion puts them only where the JSON references them.',
                null,
                $locations,
            );
        }
    }

    /**
     * @return iterable<Finding>
     */
    protected function depths(Site $site, BlocksInventory $inventory): iterable
    {
        $deeper = [];
        $locations = [];
        foreach ($inventory->depths as $path => $found) {
            $depth = $this->setDepth($site, $found['set']);
            $locations[] = "{$path}: {$found['depth']} levels (set `{$found['set']}`: {$depth})";
            if (! is_null($depth) && $found['depth'] > $depth) {
                $deeper[] = "{$path}: {$found['depth']} levels, deeper than the {$depth} of the set `{$found['set']}`";
            }
        }

        if (count($deeper) > 0) {
            yield Finding::todo(
                'Blocks are nested deeper than the depth of their set: the schema leaves the deepest ones untyped.',
                'Raise `site.pages.blocks.depth`, or the `depth` of the set in `site.blocks.sets`.',
                $deeper,
            );
        } elseif (count($locations) > 0) {
            yield Finding::info('The deepest nesting of blocks, by path.', null, $locations);
        }
    }

    /**
     * @return iterable<Finding>
     */
    protected function types(Site $site, BlocksInventory $inventory): iterable
    {
        $missing = [];
        $keys = [];
        foreach ($inventory->types() as $type => $found) {
            $keys[] = "{$type} ({$found['count']}): ".(count($found['keys']) > 0 ? implode(', ', $found['keys']) : 'no data');
            foreach ($found['sets'] as $set) {
                $types = $this->setTypes($site, $set);
                if (! is_null($types) && ! in_array($type, $types, true)) {
                    $missing[] = "{$type} ({$found['count']} blocks): set `{$set}`";
                }
            }
        }

        if (count($missing) > 0) {
            yield Finding::todo(
                'Block types found in the data have no class in their set: their blocks are read as `Folklore\\Entities\\Block`, untyped.',
                'Add a class for each one to `site.pages.blocks.types`, or to the `types` of the set in `site.blocks.sets`: its `blockSchema()` declares the keys stored.',
                $missing,
            );
        }
        if (count($keys) > 0) {
            yield Finding::info('The keys stored in the data of each block type, to write its `blockSchema()`.', null, $keys);
        }
    }

    protected function setDepth(Site $site, string $set): ?int
    {
        try {
            return (new BlockRegistry($site->config, $set))->depth();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>|null
     */
    protected function setTypes(Site $site, string $set): ?array
    {
        try {
            return array_keys((new BlockRegistry($site->config, $set))->types());
        } catch (Throwable) {
            return null;
        }
    }
}
