<?php

namespace Folklore\Upgrade\Checks;

use Folklore\Pages\BlockRegistry;
use Folklore\Pages\InvalidBlockSchema;
use Folklore\Upgrade\BlockOwner;
use Folklore\Upgrade\BlocksInventory;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\Site;
use Folklore\Upgrade\Upgrade;
use Throwable;

/**
 * The blocks of a 1.1 site, rows of `blocks` linked through `blocks_pivot`: 2.0 stores them
 * in the JSON of the records that hold them (decisions/0009, 0023, 0026), and
 * `folklore:upgrade` converts those of the pages and of the models that declare blocks.
 * It details what the conversion covers and what it can't: the rows of `blocks_pivot` by
 * owner type, the orphans, the broken references, the shared blocks, the data whose `id`,
 * `type` or `handle` differs from its row's, the depth and the types.
 * It also reports the deprecated `site.pages.blocks`, and the schemas that can't be read.
 *
 * @internal
 */
final class BlocksCheck implements Check
{
    public const KEEP_TABLES = 'Keep `blocks` and `blocks_pivot` until every model that holds blocks is converted, on every database.';

    public function title(): string
    {
        return 'Block data';
    }

    public function check(Site $site): iterable
    {
        yield from $this->config($site);
        yield from $this->uncast($site);

        try {
            $owners = BlockOwner::all($site);
            $connection = Upgrade::blocksConnection($site, $owners);
            if (! $connection->getSchemaBuilder()->hasTable('blocks_pivot')) {
                return;
            }
            $links = $connection->table('blocks_pivot')->count();
            $inventory = BlocksInventory::read($site, $connection, $owners);
        } catch (InvalidBlockSchema $e) {
            yield Finding::breaking(
                $e->getMessage(),
                'Fix the schema: `folklore:upgrade` can\'t find the blocks of the model, and stops.',
            );

            return;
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
            // What is lost when they are dropped
            yield from $this->broken($inventory);
            yield from $this->lost($inventory);

            return;
        }

        yield from $this->pivot($inventory, $links);
        yield from $this->uncovered($inventory);
        yield from $this->broken($inventory);
        yield from $this->shared($inventory);
        $conflicts = $inventory->conflicts();
        if (count($conflicts) > 0) {
            yield self::conflicts($conflicts);
        }
        yield from $this->depths($inventory);
        yield from $this->types($site, $inventory);
        yield from $this->lost($inventory);
    }

    /**
     * The JSON attributes whose schema declares blocks without `JsonDataCast`.
     *
     * @return iterable<Finding>
     */
    public function uncast(Site $site): iterable
    {
        $uncast = BlockOwner::uncast($site);
        if (count($uncast) > 0) {
            yield Finding::todo(
                'The schema of these attributes declares blocks, but they are not cast with `JsonDataCast`, which syncs the media of their blocks: `folklore:upgrade` doesn\'t convert them.',
                'Cast them with `Folklore\\JsonData\\JsonDataCast`, then run `folklore:upgrade` again. '.self::KEEP_TABLES,
                $uncast,
            );
        }
    }

    /**
     * The rows of `blocks` whose data can't be read.
     *
     * @param  list<int>  $ids
     */
    public static function unreadable(array $ids): Finding
    {
        return Finding::todo(
            count($ids).' rows of `blocks` have data that can\'t be read (a truncated JSON, or not an object): the records that reference them are not converted, rather than get empty blocks.',
            'Repair their `data` (a JSON encoded twice is read), then run `folklore:upgrade` again. '.self::KEEP_TABLES,
            array_map(fn (int $id) => "block://{$id}", array_slice($ids, 0, BlocksInventory::SAMPLE)),
        );
    }

    /**
     * The blocks and the keys their values are kept under, as `block://12: id → legacy_id`.
     *
     * @param  array<int, array<string, string>>  $kept
     * @return list<string>
     */
    private static function keptLocations(array $kept): array
    {
        $locations = [];
        foreach (array_slice($kept, 0, BlocksInventory::SAMPLE, true) as $id => $keys) {
            $locations[] = "block://{$id}: ".implode(', ', array_map(fn (string $key, string $under) => "{$key} → {$under}", array_keys($keys), $keys));
        }

        return $locations;
    }

    /**
     * The rows of `blocks` whose data has an `id`, a `type` or a `handle` that differs from
     * the row's: the conversion keeps these values under another key.
     *
     * @param  array<int, array<string, string>>  $conflicts  The key each value is kept under, by key, by id (`Upgrade::keptKeys()`).
     */
    public static function conflicts(array $conflicts): Finding
    {
        $locations = self::keptLocations($conflicts);

        return Finding::todo(
            count($conflicts).' rows of `blocks` have an `id`, a `type` or a `handle` in their data that differs from the row\'s: the conversion sets these keys from the row, and keeps the values of the data under another key.',
            'Declare these keys in the `blockSchema()` of the blocks\' types, and read them where the site read the data\'s own `id`, `type` or `handle`; or rename the keys in the data of `blocks` before converting.',
            $locations,
        );
    }

    /**
     * The rows of `blocks` that can't be read, the references to a parent, the orphans and the
     * other tables linked to blocks.
     *
     * @return iterable<Finding>
     */
    protected function lost(BlocksInventory $inventory): iterable
    {
        $lostKeys = $inventory->lostKeys();
        if (count($lostKeys) > 0) {
            yield Finding::todo(
                count($lostKeys).' blocks converted by an earlier alpha lost the `id`, `type` or `handle` of their data that differed from their row\'s: the conversion set them from the row. The values are still in the `data` of their row of `blocks`, and are lost when it is dropped.',
                'Before dropping `blocks`, copy each value from the row\'s `data` into the block\'s object in the JSON of its records, under the key given (`block://12: id → legacy_id`), and declare that key in the `blockSchema()` of its type; or drop them if the site doesn\'t need them.',
                self::keptLocations($lostKeys),
            );
        }

        if (count($inventory->unreadable) > 0) {
            yield self::unreadable(array_keys($inventory->unreadable));
        }

        if (count($inventory->circular) > 0) {
            yield Finding::info(
                count($inventory->circular).' blocks refer to one of their own parents: the conversion leaves these references out.',
                null,
                array_slice(array_keys($inventory->circular), 0, BlocksInventory::SAMPLE),
            );
        }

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

        if (count($inventory->unresolvedMorphRows) > 0) {
            yield Finding::todo(
                'Other tables link rows to ids of `blocks` through morph types that can\'t be resolved: they may link blocks, which are not moved to the blocks\' owners.',
                'These types are no model of the morph map and no class: a block model the site removed, say. Check them by hand, and move the rows that link blocks to the owner before dropping `blocks`; restoring the class, or mapping the type with `Relation::morphMap()`, resolves it.',
                array_map(fn (string $column, int $count) => "{$column}: {$count} rows", array_keys($inventory->unresolvedMorphRows), $inventory->unresolvedMorphRows),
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
                '`folklore:upgrade` converts the blocks of the pages, and of the models that declare them with `Json::blocks()` in their schema (decisions/0026). '.self::KEEP_TABLES,
                $locations,
            );
        }
        if (count($uncovered) > 0) {
            yield Finding::todo(
                'Rows of `blocks_pivot` belong to models that declare no blocks: `folklore:upgrade` doesn\'t convert them.',
                'Declare their blocks with `Json::blocks()` in their `jsonDataSchema()`: a model without a schema gets an open one (`Json::object([\'blocks\' => Json::blocks()])->additional()`) (docs/upgrade.md). '.self::KEEP_TABLES,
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
            'Declare these lists with `Json::blocks()` in the schema of their model (`\'sections\' => Json::list(Json::object([\'blocks\' => Json::blocks()]))`). '.self::KEEP_TABLES,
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
    protected function config(Site $site): iterable
    {
        $deprecated = $site->config->get(BlockRegistry::DEPRECATED_CONFIG.'.types');
        if (! is_array($deprecated) || count($deprecated) === 0) {
            return;
        }
        if (BlockRegistry::configKey($site->config) === BlockRegistry::DEPRECATED_CONFIG) {
            yield Finding::deprecated(
                '`site.pages.blocks` is deprecated: the block types are the site\'s, in `site.blocks`, for the pages and the other models.',
                'Move `types` and `depth` from `site.pages.blocks` to `site.blocks`.',
            );
        } else {
            yield Finding::todo(
                '`site.blocks.types` and the deprecated `site.pages.blocks.types` are both set: `site.pages.blocks` is ignored.',
                'Move the types of `site.pages.blocks` that `site.blocks` lacks to it, then remove `site.pages.blocks`.',
            );
        }
    }

    /**
     * @return iterable<Finding>
     */
    protected function depths(BlocksInventory $inventory): iterable
    {
        $deeper = [];
        $locations = [];
        foreach ($inventory->depths as $path => $found) {
            $locations[] = "{$path}: {$found['depth']} levels (schema: {$found['levels']})";
            if ($found['depth'] > $found['levels']) {
                $deeper[] = "{$path}: {$found['depth']} levels, deeper than the {$found['levels']} of its schema";
            }
        }

        if (count($deeper) > 0) {
            yield Finding::todo(
                'Blocks are nested deeper than the depth of their list: the schema leaves the deepest ones untyped.',
                'Raise `site.blocks.depth`, or the `depth()` of the model\'s `Json::blocks()`.',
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
        try {
            $registered = array_keys((new BlockRegistry($site->config))->types());
        } catch (Throwable) {
            $registered = null;
        }
        $missing = [];
        $keys = [];
        foreach ($inventory->types() as $type => $found) {
            $keys[] = "{$type} ({$found['count']}): ".(count($found['keys']) > 0 ? implode(', ', $found['keys']) : 'no data');
            foreach ($found['lists'] as $list) {
                // The blocks of blocks may be of any type of the site
                $types = str_ends_with($list, BlocksInventory::NESTED) ? $registered : ($inventory->depths[$list]['types'] ?? null);
                if (! is_null($types) && ! in_array($type, $types, true)) {
                    $missing[] = "{$type} ({$found['count']} blocks): {$list}";
                }
            }
        }

        if (count($missing) > 0) {
            yield Finding::todo(
                'Block types found in the data are not offered by the list that holds them: their blocks are read as `Folklore\\Entities\\Block`, untyped, or fail its rules.',
                'Add a class for each one to `site.blocks.types`, whose `blockSchema()` declares the keys stored, and offer it in the `Json::blocks()` of the model (`onlyTypes()`, `exceptTypes()`).',
                $missing,
            );
        }
        if (count($keys) > 0) {
            yield Finding::info('The keys stored in the data of each block type, to write its `blockSchema()`.', null, $keys);
        }
    }
}
