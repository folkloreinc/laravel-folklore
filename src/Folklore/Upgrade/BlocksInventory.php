<?php

namespace Folklore\Upgrade;

use Folklore\Models\Block;
use Folklore\Pages\BlockPaths;
use Folklore\Upgrade\Checks\StoredReferencesCheck;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Throwable;

/**
 * The rows of `blocks` and `blocks_pivot` of a 1.1 site, read with the references to them in
 * the JSON of its models, for `folklore:upgrade --check` (docs/decisions/0026): what the
 * conversion covers, and what it can't.
 */
final class BlocksInventory
{
    /**
     * How many ids or locations a list keeps.
     */
    /**
     * The mark of the paths that reach blocks of blocks, in `lists`.
     */
    public const NESTED = ' (nested)';

    public const SAMPLE = 50;

    /**
     * The rows of `blocks`: the type, the keys of the data, and the blocks it references.
     *
     * @var array<int, array{type: string, keys: list<string>, children: list<int>}>
     */
    public array $blocks = [];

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
     * @param  list<BlockOwner>  $blockOwners  The models that hold blocks.
     */
    private function __construct(
        public readonly array $blockOwners,
    ) {}

    /**
     * Reads the site's blocks, or null when it has no `blocks` table.
     */
    public static function read(Site $site, Connection $connection): ?self
    {
        $schema = $connection->getSchemaBuilder();
        if (! $schema->hasTable('blocks')) {
            return null;
        }

        $inventory = new self(BlockOwner::all($site));
        $inventory->readBlocks($connection);
        $inventory->readPivot($connection);
        $inventory->readOwners();
        $inventory->readModels($site);
        $inventory->readMorphRows($connection);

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
            foreach ($block['children'] as $child) {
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
     * The blocks that are referenced more than once in the JSON, from records or other
     * blocks: the locations, by id.
     *
     * @return array<int, list<string>>
     */
    public function sharedByReferences(): array
    {
        $locations = $this->references;
        foreach ($this->blocks as $id => $block) {
            foreach ($block['children'] as $child) {
                $locations[$child][] = "block://{$id} blocks";
            }
        }

        return array_filter($locations, fn (array $found) => count($found) > 1);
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
     * Whether `blocks` and `blocks_pivot` can be dropped: no JSON references them, and every
     * block of `blocks_pivot` that exists is in the JSON of its owner.
     */
    public function droppable(): bool
    {
        if ($this->hasReferences() || ! $this->covered()) {
            return false;
        }
        foreach (array_keys($this->owners) as $id) {
            if (isset($this->blocks[$id]) && ! isset($this->converted[$id])) {
                return false;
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

    private function readBlocks(Connection $connection): void
    {
        $connection->table('blocks')->select(['id', 'type', 'data'])->orderBy('id')->lazyById(Upgrade::CHUNK)
            ->each(function (object $row) {
                $data = is_string($row->data ?? null) ? json_decode($row->data, true) : null;
                $data = is_array($data) ? $data : [];
                $children = [];
                foreach (is_array($data['blocks'] ?? null) ? $data['blocks'] : [] as $item) {
                    $child = Upgrade::blockReference($item);
                    if (! is_null($child)) {
                        $children[] = $child;
                    }
                }
                $type = $row->type ?? null;
                $this->blocks[self::int($row->id ?? null)] = [
                    'type' => is_string($type) && $type !== '' ? $type : 'block',
                    'keys' => array_map(fn (int|string $key): string => (string) $key, array_keys($data)),
                    'children' => $children,
                ];
            });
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
                $found['missingOwners'] = count(array_filter($ids, fn (string $id) => ! isset($existing[$id])));
            }
            $this->pivot[$type] = $found;
        }
        ksort($this->pivot);
    }

    /**
     * The references at the paths of the models that hold blocks, with the depth they reach
     * and the blocks each path reaches, and those elsewhere in their JSON.
     */
    private function readOwners(): void
    {
        foreach ($this->blockOwners as $owner) {
            $model = new $owner->model;
            if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
                continue;
            }
            $short = class_basename($owner->model);
            foreach ($owner->fullPaths() as $path => $list) {
                $this->depths["{$owner->model} {$path}"] = ['depth' => 0, 'levels' => $list->getDepth(), 'types' => $list->getTypes()];
            }
            $this->rows($model, array_keys($owner->paths), function (string $attribute, array $data, string $key) use ($owner, $short) {
                foreach (array_keys($owner->paths[$attribute] ?? []) as $path) {
                    $list = "{$owner->model} {$attribute}.{$path}";
                    $depths = &$this->depths[$list];
                    $data = BlockPaths::map($data, $path, function (array $blocks, string $concrete) use ($attribute, $list, $short, $key, &$depths) {
                        $depths['depth'] = max($depths['depth'], $this->walkList($blocks, "{$short}#{$key} {$attribute}.{$concrete}", $list, 1, []));

                        // Left out of the search for references elsewhere
                        return [];
                    });
                    unset($depths);
                }
                $this->collect($data, "{$short}#{$key} {$attribute}", $owner->model.' '.$attribute);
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
     * The rows of other tables than `blocks_pivot` whose morph type is a block's model.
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
        $types = [Relation::getMorphAlias(Block::class)];
        foreach ($this->pivot as $type => $owner) {
            if ($owner['table'] === 'blocks' && ! in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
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
                if (! str_ends_with($column, '_type') || ! in_array(substr($column, 0, -5).'_id', $columns, true)) {
                    continue;
                }
                $count = $connection->table($table)->whereIn($column, $types)->count();
                if ($count > 0) {
                    $this->morphRows["{$table}.{$column}"] = $count;
                }
            }
        }
    }

    /**
     * Walks a list of blocks at a path: records the references and the blocks it reaches, and gives the
     * depth it reaches, through the rows of `blocks` and the blocks already converted.
     *
     * @param  array<array-key, mixed>  $items
     * @param  list<int>  $ancestors
     */
    private function walkList(array $items, string $location, string $list, int $level, array $ancestors): int
    {
        $depth = 0;
        foreach ($items as $item) {
            if (is_array($item)) {
                $converted = $item['id'] ?? null;
                if (is_int($converted) || (is_string($converted) && ctype_digit($converted))) {
                    $this->converted[(int) $converted] = true;
                }
                $nested = is_array($item['blocks'] ?? null) ? $this->walkList($item['blocks'], $location, $list, $level + 1, $ancestors) : 0;
                $depth = max($depth, 1 + $nested);

                continue;
            }
            $id = Upgrade::blockReference($item);
            if (is_null($id)) {
                continue;
            }
            $this->references[$id][] = $location;
            $depth = max($depth, 1 + $this->blockDepth($id, $list, [...$ancestors, $id], $level > 1));
        }

        return $depth;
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
            if (! in_array($child, $ancestors, true)) {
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
                    $data = is_string($row->{$attribute} ?? null) ? json_decode($row->{$attribute}, true) : null;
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
