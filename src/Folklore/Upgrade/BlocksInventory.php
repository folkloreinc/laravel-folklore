<?php

namespace Folklore\Upgrade;

use Folklore\Models\Block;
use Folklore\Pages\BlockPaths;
use Folklore\Pages\BlockRegistry;
use Folklore\Pages\BlocksType;
use Folklore\Pages\InvalidBlockSchema;
use Folklore\Upgrade\Checks\StoredReferencesCheck;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Throwable;

/**
 * The rows of `blocks` and `blocks_pivot` of a 1.1 site, read with the references to them in
 * the JSON of its models, for `folklore:upgrade --check` (docs/decisions/0026): what the
 * conversion covers, and what it can't.
 *
 * @internal
 */
final class BlocksInventory
{
    /**
     * The mark of the paths that reach blocks of blocks, in `lists`.
     */
    public const NESTED = ' (nested)';

    /**
     * The mark of the locations of blocks converted before, in `sharedByReferences()`.
     */
    public const CONVERTED = ' (converted)';

    /**
     * How many ids or locations a list keeps.
     */
    public const SAMPLE = 50;

    /**
     * The rows of `blocks`: the type, the keys of the data, the blocks it references where
     * the schema of its type declares blocks, and those it references elsewhere in its data.
     *
     * @var array<int, array{type: string, keys: list<string>, children: list<int>, stray: list<int>}>
     */
    public array $blocks = [];

    /**
     * The rows of `blocks` whose data can't be read.
     *
     * @var array<int, true>
     */
    public array $unreadable = [];

    /**
     * The rows of `blocks` whose data has an `id`, a `type` or a `handle` that differs from
     * the row's: the key each value is kept under, by key, by id (`Upgrade::keptKeys()`).
     *
     * @var array<int, array<string, string>>
     */
    public array $keptKeys = [];

    /**
     * The values of the data of `keptKeys`, by key, by id.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $keptValues = [];

    /**
     * The blocks converted before whose object doesn't hold the `id`, `type` or `handle` of
     * their data that differs from their row's: a conversion of an earlier alpha replaced
     * them. The key the conversion keeps each value under now, by key, by id.
     *
     * @var array<int, array<string, string>>
     */
    public array $lostKeys = [];

    /**
     * The references of blocks to one of their own parents, as `block://1 blocks → block://1`.
     *
     * @var array<string, true>
     */
    public array $circular = [];

    /**
     * Where each block is in the JSON of the records: its references, and its objects
     * converted before (with `CONVERTED`), by block id.
     *
     * @var array<int, list<string>>
     */
    public array $occurrences = [];

    /**
     * The owners of `blocks_pivot` that don't exist any more, as `type#id`.
     *
     * @var array<string, true>
     */
    public array $missingOwners = [];

    /**
     * The rows of `blocks_pivot` by owner type: how many rows and owners, whether the
     * conversion covers them (the owner holds blocks, or is a block), the rows to an owner
     * or a block that doesn't exist.
     *
     * @var array<string, array{rows: int, owners: int, covered: bool, table: string|null, missingOwners: int, missingBlocks: int}>
     */
    public array $pivot = [];

    /**
     * The references to a block in the JSON of the records, at the paths of the models that
     * hold blocks or elsewhere: their locations (`Model#12 data.blocks`), by block id.
     *
     * @var array<int, list<string>>
     */
    public array $references = [];

    /**
     * The references outside the paths that the conversion reads, by `Model attribute.path`.
     *
     * @var array<string, int>
     */
    public array $uncovered = [];

    /**
     * The owners of each block in `blocks_pivot`, as `type#id`.
     *
     * @var array<int, list<string>>
     */
    public array $owners = [];

    /**
     * The deepest level of blocks found under each path of a model that holds blocks, as
     * `Model attribute.path`, with the levels and the types its `Json::blocks()` offers.
     *
     * @var array<string, array{depth: int, levels: int, types: list<string>}>
     */
    public array $depths = [];

    /**
     * The paths that reach each block, as `Model attribute.path`, by block id: with
     * `NESTED` for the blocks of blocks, whose types the list doesn't restrict.
     *
     * @var array<int, array<string, true>>
     */
    public array $lists = [];

    /**
     * The blocks already converted: the ids of rows of `blocks` found as objects at the paths.
     *
     * @var array<int, true>
     */
    public array $converted = [];

    /**
     * The rows that refer to a block in other tables than `blocks_pivot`, by `table.column`:
     * a pivot that the site declared on its block model (`medias_pivot`…).
     *
     * @var array<string, int>
     */
    public array $morphRows = [];

    /**
     * The rows of other tables whose morph type can't be resolved, a class that doesn't
     * exist any more (a block model the site removed, say), and whose morph id is the id of
     * a row of `blocks`, by `table.column type`: they may link blocks, to check by hand.
     *
     * @var array<string, int>
     */
    public array $unresolvedMorphRows = [];

    /**
     * @param  list<BlockOwner>  $blockOwners  The models that hold blocks.
     */
    private function __construct(
        public readonly array $blockOwners,
        private readonly ?BlocksType $list,
    ) {}

    /**
     * Reads the site's blocks, on the connection of `blocks` (`Upgrade::blocksConnection()`),
     * or null when it has no `blocks` table.
     *
     * @param  list<BlockOwner>|null  $owners  The models that hold blocks, `BlockOwner::all()` by default.
     *
     * @throws InvalidBlockSchema
     */
    public static function read(Site $site, Connection $connection, ?array $owners = null): ?self
    {
        $schema = $connection->getSchemaBuilder();
        if (! $schema->hasTable('blocks')) {
            return null;
        }

        try {
            $list = (new BlockRegistry($site->config))->listSchema();
        } catch (Throwable) {
            // The types are reported by the check of the types
            $list = null;
        }
        $inventory = new self($owners ?? BlockOwner::all($site), $list);
        $inventory->readBlocks($connection);
        $inventory->readPivot($connection);
        $inventory->readOwners($site);
        $inventory->readModels($site);
        $inventory->readMorphRows($connection);
        $inventory->readStray();

        return $inventory;
    }

    /**
     * The blocks with no row in `blocks_pivot` and no reference in any JSON read.
     *
     * @return list<int>
     */
    public function orphans(): array
    {
        $children = [];
        foreach ($this->blocks as $block) {
            foreach ([...$block['children'], ...$block['stray']] as $child) {
                $children[$child] = true;
            }
        }

        return array_values(array_filter(
            array_keys($this->blocks),
            fn (int $id) => ! isset($this->owners[$id]) && ! isset($this->references[$id]) && ! isset($children[$id]),
        ));
    }

    /**
     * The references to rows of `blocks` that don't exist: their locations.
     *
     * @return list<string>
     */
    public function brokenReferences(): array
    {
        $broken = [];
        foreach ($this->references as $id => $locations) {
            if (! isset($this->blocks[$id])) {
                foreach ($locations as $location) {
                    $broken[] = "{$location} → block://{$id}";
                }
            }
        }
        foreach ($this->blocks as $id => $block) {
            foreach ($block['children'] as $child) {
                if (! isset($this->blocks[$child])) {
                    $broken[] = "block://{$id} blocks → block://{$child}";
                }
            }
        }

        return $broken;
    }

    /**
     * The blocks that more than one owner has in `blocks_pivot`: their owners, by id.
     *
     * @return array<int, list<string>>
     */
    public function sharedByPivot(): array
    {
        return array_filter($this->owners, fn (array $owners) => count($owners) > 1);
    }

    /**
     * The blocks that the conversion would copy more than once: referenced more than once in
     * the JSON, from records or blocks not converted yet, or referenced where a copy of them
     * was converted before. The locations, by id.
     *
     * @return array<int, list<string>>
     */
    public function sharedByReferences(): array
    {
        $locations = $this->occurrences;
        $pending = $this->references;
        foreach ($this->blocks as $id => $block) {
            // The row of a block converted before is not read again
            if (isset($this->converted[$id])) {
                continue;
            }
            foreach ($block['children'] as $child) {
                $locations[$child][] = "block://{$id} blocks";
                $pending[$child] = true;
            }
        }

        return array_filter($locations, fn (array $found, int $id) => count($found) > 1 && isset($pending[$id]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The blocks that the conversion reaches, not converted yet, whose data has an `id`, a
     * `type` or a `handle` that differs from their row's: the key the conversion keeps each
     * value under, by key, by id. An orphan block, or one that only a record the conversion
     * doesn't read links, is left out: the conversion doesn't write it.
     *
     * @return array<int, array<string, string>>
     */
    public function conflicts(): array
    {
        return array_filter(
            array_diff_key($this->keptKeys, $this->converted),
            fn (int $id) => isset($this->lists[$id]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The blocks converted before whose object lost an `id`, a `type` or a `handle` of their
     * data that differs from their row's (`lostKeys`), by id.
     *
     * @return array<int, array<string, string>>
     */
    public function lostKeys(): array
    {
        $lost = $this->lostKeys;
        ksort($lost);

        return $lost;
    }

    /**
     * The types of the blocks that the paths reach, with how many blocks, the keys of their
     * data, and the paths that reach them, as `Model attribute.path`.
     *
     * @return array<string, array{count: int, keys: list<string>, lists: list<string>}>
     */
    public function types(): array
    {
        $types = [];
        foreach ($this->blocks as $id => $block) {
            $type = $block['type'];
            $types[$type] ??= ['count' => 0, 'keys' => [], 'lists' => []];
            $types[$type]['count']++;
            $types[$type]['keys'] = array_values(array_unique([...$types[$type]['keys'], ...$block['keys']]));
            $types[$type]['lists'] = array_values(array_unique([...$types[$type]['lists'], ...array_keys($this->lists[$id] ?? [])]));
        }
        foreach ($types as $type => $found) {
            sort($found['keys']);
            sort($found['lists']);
            $types[$type] = $found;
        }
        ksort($types);

        return $types;
    }

    /**
     * Whether the conversion covers every row of `blocks_pivot` and every reference.
     */
    public function covered(): bool
    {
        foreach ($this->pivot as $owner) {
            if (! $owner['covered']) {
                return false;
            }
        }

        return count($this->uncovered) === 0;
    }

    /**
     * Whether `blocks` and `blocks_pivot` can be dropped: no JSON of the models that hold
     * blocks or of the site's other models references them, at any key, no other table links
     * rows to them (or may link them, through a type that can't be resolved), and every block of `blocks_pivot` that exists is in the JSON of its owner,
     * unless its owners don't exist any more.
     */
    public function droppable(): bool
    {
        if ($this->hasReferences() || ! $this->covered() || count($this->morphRows) > 0 || count($this->unresolvedMorphRows) > 0) {
            return false;
        }
        foreach ($this->owners as $id => $owners) {
            if (! isset($this->blocks[$id]) || isset($this->converted[$id])) {
                continue;
            }
            foreach ($owners as $owner) {
                if (! isset($this->missingOwners[$owner])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether references to blocks remain in the JSON of the records.
     */
    public function hasReferences(): bool
    {
        return count($this->references) > 0;
    }

    /**
     * Reads the rows of `blocks`: the blocks of each one where the schema of its type
     * declares them (`columns.*.items`), or at `blocks` for a type the site doesn't have, and
     * the references elsewhere in its data.
     */
    private function readBlocks(Connection $connection): void
    {
        $columns = $connection->getSchemaBuilder()->hasColumn('blocks', 'handle') ? ['id', 'type', 'handle', 'data'] : ['id', 'type', 'data'];
        $connection->table('blocks')->select($columns)->orderBy('id')->lazyById(Upgrade::CHUNK)
            ->each(function (object $row) {
                $id = self::int($row->id ?? null);
                $data = Upgrade::blockData($row->data ?? null);
                if (is_null($data)) {
                    $this->unreadable[$id] = true;
                    $data = [];
                }
                $kept = Upgrade::keptKeys($id, $row->type ?? null, $row->handle ?? null, $data);
                if (count($kept) > 0) {
                    $this->keptKeys[$id] = $kept;
                    $this->keptValues[$id] = array_intersect_key($data, $kept);
                }
                $type = Upgrade::blockType($row->type ?? null);
                $children = [];
                $rest = $data;
                foreach (is_null($this->list) ? ['blocks' => null] : Upgrade::nestedLists(['type' => $type], $this->list) as $path => $nested) {
                    $rest = BlockPaths::map($rest, $path, function (array $items) use (&$children): array {
                        foreach ($items as $item) {
                            $child = Upgrade::blockReference($item);
                            if (! is_null($child)) {
                                $children[] = $child;
                            }
                        }

                        return [];
                    });
                }
                $stray = [];
                array_walk_recursive($rest, function (mixed $value) use (&$stray) {
                    $child = Upgrade::blockReference($value);
                    if (! is_null($child)) {
                        $stray[] = $child;
                    }
                });
                $this->blocks[$id] = [
                    'type' => $type,
                    'keys' => array_map(fn (int|string $key): string => (string) $key, array_keys($data)),
                    'children' => $children,
                    'stray' => $stray,
                ];
            });
    }

    /**
     * The references in the data of the rows of `blocks` outside their lists of blocks, which
     * the conversion copies as they are: of the blocks not converted yet, since a converted
     * block's references are read in its record.
     */
    private function readStray(): void
    {
        foreach ($this->blocks as $id => $block) {
            if (count($block['stray']) === 0 || isset($this->converted[$id])) {
                continue;
            }
            $where = "{$block['type']} block data";
            $this->uncovered[$where] = ($this->uncovered[$where] ?? 0) + count($block['stray']);
            foreach ($block['stray'] as $child) {
                $this->references[$child][] = "block://{$id} data";
            }
        }
    }

    private function readPivot(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();
        if (! $schema->hasTable('blocks_pivot')) {
            return;
        }

        $tables = ['blocks'];
        foreach ($this->blockOwners as $owner) {
            $tables[] = $owner->table();
        }
        $owners = [];
        $connection->table('blocks_pivot')->select(['block_id', 'blockable_type', 'blockable_id'])->orderBy('block_id')->orderBy('blockable_type')->orderBy('blockable_id')->lazy(Upgrade::CHUNK)
            ->each(function (object $row) use ($tables, &$owners) {
                $type = self::string($row->blockable_type ?? null);
                $ownerId = self::string($row->blockable_id ?? null);
                if (! array_key_exists($type, $this->pivot)) {
                    $table = BlockOwner::morphTable($type);
                    $this->pivot[$type] = ['rows' => 0, 'owners' => 0, 'covered' => in_array($table, $tables, true), 'table' => $table, 'missingOwners' => 0, 'missingBlocks' => 0];
                }
                $this->pivot[$type]['rows']++;
                $owners[$type][$ownerId] = true;
                $owner = "{$type}#{$ownerId}";
                $id = self::int($row->block_id ?? null);
                if (! in_array($owner, $this->owners[$id] ?? [], true)) {
                    $this->owners[$id][] = $owner;
                }
                if (! isset($this->blocks[$id])) {
                    $this->pivot[$type]['missingBlocks']++;
                }
            });

        foreach ($this->pivot as $type => $found) {
            $ids = array_map(fn (int|string $id): string => (string) $id, array_keys($owners[$type] ?? []));
            $found['owners'] = count($ids);
            $table = $found['table'];
            if (! is_null($table) && $schema->hasTable($table)) {
                $existing = [];
                foreach (array_chunk($ids, 1000) as $chunk) {
                    foreach ($connection->table($table)->whereIn('id', $chunk)->pluck('id') as $id) {
                        $existing[self::string($id)] = true;
                    }
                }
                $missing = array_values(array_filter($ids, fn (string $id) => ! isset($existing[$id])));
                $found['missingOwners'] = count($missing);
                foreach ($missing as $id) {
                    $this->missingOwners["{$type}#{$id}"] = true;
                }
            }
            $this->pivot[$type] = $found;
        }
        ksort($this->pivot);
    }

    /**
     * The references at the paths of the models that hold blocks, with the depth they reach
     * and the blocks each path reaches, and those elsewhere in their JSON, in every JSON
     * attribute: within the blocks converted before too, outside their lists of blocks.
     */
    private function readOwners(Site $site): void
    {
        $references = new StoredReferencesCheck;
        foreach ($this->blockOwners as $owner) {
            $model = new $owner->model;
            if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
                continue;
            }
            $short = class_basename($owner->model);
            foreach ($owner->fullPaths() as $path => $list) {
                $this->depths["{$owner->model} {$path}"] = ['depth' => 0, 'levels' => $list->getDepth(), 'types' => $list->getTypes()];
            }
            try {
                $attributes = array_keys($references->jsonAttributes($model));
            } catch (Throwable) {
                $attributes = [];
            }
            $attributes = array_values(array_unique([...array_keys($owner->paths), ...array_map(fn (int|string $attribute): string => (string) $attribute, $attributes)]));
            $this->rows($model, $attributes, function (string $attribute, array $data, string $key) use ($owner, $short) {
                $uncovered = $owner->model.' '.$attribute;
                foreach ($owner->paths[$attribute] ?? [] as $path => $blocksList) {
                    $list = "{$owner->model} {$attribute}.{$path}";
                    $depths = &$this->depths[$list];
                    $data = BlockPaths::map($data, $path, function (array $blocks, string $concrete) use ($attribute, $blocksList, $list, $uncovered, $short, $key, &$depths) {
                        $depths['depth'] = max($depths['depth'], $this->walkList($blocks, $blocksList, "{$short}#{$key} {$attribute}.{$concrete}", $list, $uncovered, 1, []));

                        // Left out of the search for references elsewhere
                        return [];
                    });
                    unset($depths);
                }
                $this->collect($data, "{$short}#{$key} {$attribute}", $uncovered);
            });
        }
    }

    /**
     * The references in the JSON of the site's other models, which the conversion doesn't read.
     */
    private function readModels(Site $site): void
    {
        $owners = [];
        foreach ($this->blockOwners as $owner) {
            $owners[] = $owner->model;
        }
        $references = new StoredReferencesCheck;
        foreach ($site->models() as $class) {
            if (in_array($class, $owners, true)) {
                continue;
            }
            try {
                $model = new $class;
                if ($model->getTable() === 'blocks' || ! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
                    continue;
                }
                $short = class_basename($class);
                $this->rows($model, array_keys($references->jsonAttributes($model)), function (string $attribute, array $data, string $key) use ($class, $short) {
                    $this->collect($data, "{$short}#{$key} {$attribute}", $class.' '.$attribute);
                });
            } catch (Throwable) {
                continue;
            }
        }
    }

    /**
     * The rows of other tables than `blocks_pivot` whose morph type is a block's model: the
     * morph alias of `Folklore\Models\Block`, a subclass of it, or a model whose table is
     * `blocks`. The rows whose type can't be resolved, and whose morph id is the id of a row
     * of `blocks`, are listed apart.
     */
    private function readMorphRows(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();
        try {
            $tables = [];
            foreach ($schema->getTables() as $table) {
                $tables[] = $table['name'];
            }
        } catch (Throwable) {
            return;
        }
        $known = [Relation::getMorphAlias(Block::class) => true];
        foreach ($this->pivot as $type => $owner) {
            if ($owner['table'] === 'blocks') {
                $known[$type] = true;
            }
        }
        $kinds = [];
        foreach ($tables as $table) {
            if (in_array($table, ['blocks', 'blocks_pivot'], true)) {
                continue;
            }
            try {
                $columns = $schema->getColumnListing($table);
            } catch (Throwable) {
                continue;
            }
            foreach ($columns as $column) {
                $idColumn = substr($column, 0, -5).'_id';
                if (! str_ends_with($column, '_type') || ! in_array($idColumn, $columns, true)) {
                    continue;
                }
                try {
                    $types = $connection->table($table)->whereNotNull($column)->distinct()->pluck($column);
                } catch (Throwable) {
                    continue;
                }
                $count = 0;
                foreach ($types as $type) {
                    $type = self::string($type);
                    $kind = $kinds[$type] ??= isset($known[$type]) ? 'block' : self::morphKind($type);
                    if ($kind === 'block') {
                        $count += $connection->table($table)->where($column, $type)->count();
                    } elseif ($kind === 'unresolved') {
                        $linked = $this->rowsLinkingBlocks($connection, $table, $column, $idColumn, $type);
                        if ($linked > 0) {
                            $this->unresolvedMorphRows["{$table}.{$column} {$type}"] = $linked;
                        }
                    }
                }
                if ($count > 0) {
                    $this->morphRows["{$table}.{$column}"] = $count;
                }
            }
        }
        ksort($this->unresolvedMorphRows);
    }

    /**
     * Whether a morph type is a block's model (`block`), a type that can't be resolved
     * (`unresolved`: no model of the morph map, and no class), or something else (`other`).
     */
    private static function morphKind(string $type): string
    {
        $class = Relation::getMorphedModel($type) ?? $type;
        if (! class_exists($class)) {
            return 'unresolved';
        }
        if (is_a($class, Block::class, true)) {
            return 'block';
        }

        return BlockOwner::morphTable($type) === 'blocks' ? 'block' : 'other';
    }

    /**
     * The rows of a type that can't be resolved whose morph id is the id of a row of `blocks`:
     * the others can't link a block that still exists. Every row of the type when the ids
     * can't be compared.
     */
    private function rowsLinkingBlocks(Connection $connection, string $table, string $column, string $idColumn, string $type): int
    {
        $rows = $connection->table($table)->where($column, $type);
        try {
            return (clone $rows)->whereIn($idColumn, fn (Builder $query) => $query->select('id')->from('blocks'))->count();
        } catch (Throwable) {
            return $rows->count();
        }
    }

    /**
     * Walks a list of blocks at a path: records the references and the blocks it reaches, and gives the
     * depth it reaches, through the rows of `blocks` and the blocks already converted. In a
     * block converted before, its lists of blocks are walked where the schema of its type
     * declares them, and a reference elsewhere is outside the converted paths.
     *
     * @param  array<array-key, mixed>  $items
     * @param  list<int>  $ancestors
     */
    private function walkList(array $items, BlocksType $blocksList, string $location, string $list, string $uncovered, int $level, array $ancestors): int
    {
        $depth = 0;
        foreach ($items as $item) {
            if (is_array($item)) {
                $converted = $item['id'] ?? null;
                if (is_int($converted) || (is_string($converted) && ctype_digit($converted))) {
                    $this->converted[(int) $converted] = true;
                    $this->occurrences[(int) $converted][] = $location.self::CONVERTED;
                    $this->readKept((int) $converted, $item);
                }
                $nested = 0;
                foreach (Upgrade::nestedLists($item, $blocksList) as $path => $nestedList) {
                    $item = BlockPaths::map($item, $path, function (array $blocks) use ($nestedList, $location, $list, $uncovered, $level, $ancestors, &$nested): array {
                        $nested = max($nested, $this->walkList($blocks, $nestedList, $location, $list, $uncovered, $level + 1, $ancestors));

                        return [];
                    });
                }
                $this->collect($item, $location, $uncovered);
                $depth = max($depth, 1 + $nested);

                continue;
            }
            $id = Upgrade::blockReference($item);
            if (is_null($id)) {
                continue;
            }
            $this->references[$id][] = $location;
            $this->occurrences[$id][] = $location;
            $depth = max($depth, 1 + $this->blockDepth($id, $list, [...$ancestors, $id], $level > 1));
        }

        return $depth;
    }

    /**
     * Notes the values of a block's data that its object converted before doesn't hold under
     * the key the conversion keeps them under: an earlier alpha replaced them with its row's.
     *
     * @param  array<array-key, mixed>  $object
     */
    private function readKept(int $id, array $object): void
    {
        foreach ($this->keptKeys[$id] ?? [] as $key => $under) {
            if (! array_key_exists($under, $object) || $object[$under] !== ($this->keptValues[$id][$key] ?? null)) {
                $this->lostKeys[$id][$key] = $under;
            }
        }
    }

    /**
     * The depth of a block's own blocks, from its row.
     *
     * @param  list<int>  $ancestors
     */
    private function blockDepth(int $id, string $list, array $ancestors, bool $nested = false): int
    {
        if (! isset($this->blocks[$id])) {
            return 0;
        }
        // The types of a block's blocks are not restricted by the list: they are noted apart
        $this->lists[$id][$nested ? $list.self::NESTED : $list] = true;
        $depth = 0;
        foreach ($this->blocks[$id]['children'] as $child) {
            if (in_array($child, $ancestors, true)) {
                $this->circular["block://{$id} blocks → block://{$child}"] = true;
            } else {
                $depth = max($depth, 1 + $this->blockDepth($child, $list, [...$ancestors, $child], true));
            }
        }

        return $depth;
    }

    /**
     * Records the references to blocks anywhere in a value.
     */
    private function collect(mixed $value, string $location, string $uncovered): void
    {
        $id = Upgrade::blockReference($value);
        if (! is_null($id)) {
            $this->references[$id][] = $location;
            $this->occurrences[$id][] = $location;
            $this->uncovered[$uncovered] = ($this->uncovered[$uncovered] ?? 0) + 1;

            return;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collect($item, $location, $uncovered);
            }
        }
    }

    /**
     * Reads the JSON attributes of a model's raw rows, deleted ones included.
     *
     * @param  array<int, string>  $attributes
     * @param  callable(string, array<array-key, mixed>, string): void  $callback
     */
    private function rows(Model $model, array $attributes, callable $callback): void
    {
        if (count($attributes) === 0) {
            return;
        }
        $key = $model->getKeyName();
        $model->getConnection()->table($model->getTable())->select([$key, ...$attributes])->orderBy($key)->lazyById(Upgrade::CHUNK, $key)
            ->each(function (object $row) use ($attributes, $key, $callback) {
                foreach ($attributes as $attribute) {
                    $data = is_string($row->{$attribute} ?? null) ? Upgrade::decodeJson($row->{$attribute}) : null;
                    if (is_array($data)) {
                        $callback($attribute, $data, self::string($row->{$key} ?? null));
                    }
                }
            });
    }

    private static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }
}
