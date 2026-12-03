<?php

namespace Folklore\Upgrade;

use Folklore\Eloquent\MediaUsagesSync;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\UnionType;
use Folklore\Pages\BlockPaths;
use Folklore\Pages\BlocksType;
use Folklore\Pages\InvalidBlockSchema;
use Folklore\ServiceProvider;
use Folklore\Upgrade\Checks\BlocksCheck;
use Folklore\Upgrade\Checks\MediasCheck;
use Folklore\Upgrade\Checks\RemovedModulesCheck;
use Folklore\Upgrade\Checks\StoredReferencesCheck;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * What `folklore:upgrade` changes in a 1.1 site (docs/upgrade.md, step 4): the modules
 * it uses and the media reference key it stores, in `config/site.php`, and the rows of
 * `medias_pivot` that 1.x wrote without a handle for JSON references.
 *
 * @internal
 */
final class Upgrade
{
    /**
     * The path of the site's config file, from its base path.
     */
    public const CONFIG_FILE = 'config/site.php';

    /**
     * The traits of laravel-mediatheque 2, whose media `MediaUsagesSync` syncs, and 1.x.
     */
    public const HAS_MEDIAS = 'Folklore\\Mediatheque\\Concerns\\HasMedias';

    public const LEGACY_HAS_MEDIAS = 'Folklore\\Mediatheque\\Support\\Traits\\HasMedias';

    /**
     * The models of the pages module, whose JSON data syncs media.
     *
     * @var list<class-string<Model>>
     */
    public const PAGES_MODELS = ['Folklore\\Models\\Page', 'Folklore\\Models\\Block'];

    /**
     * How many rows of a model are read at a time.
     */
    public const CHUNK = 500;

    /**
     * What the upgrade changes in the site. Without `$config`, only its data: the config
     * part isn't read, and the plan sets nothing in `config/site.php` (`--data-only`).
     */
    public function plan(Site $site, bool $config = true): UpgradePlan
    {
        $notes = [];
        $usage = ModuleUsage::of($site);
        $config = $config
            ? $this->writable($site, [...$this->modules($site, $usage, $notes), ...$this->medias($site, $usage, $notes)], $notes)
            : [];
        $rows = $this->mediaPivotRows($site, $usage, $notes);
        $blocks = $this->convertBlocks($site, false);
        if (is_null($blocks)) {
            foreach ((new BlocksCheck)->check($site) as $finding) {
                $notes[] = $finding;
            }
        } else {
            foreach ((new BlocksCheck)->uncast($site) as $finding) {
                $notes[] = $finding;
            }
            if ($blocks->left > 0) {
                $notes[] = Finding::todo(
                    "{$blocks->left} rows of `blocks_pivot` link blocks that no converted record references, or blocks of models that don't declare blocks: they aren't converted, and `blocks` and `blocks_pivot` stay.",
                    'Declare the blocks of these models with `Json::blocks()` in their `jsonDataSchema()`, then run `folklore:upgrade` again; `folklore:upgrade --check` details them (decisions/0026).',
                    array_map(fn (string $type, int $count) => "{$type}: {$count} rows", array_keys($blocks->leftByOwner), $blocks->leftByOwner),
                );
            }
            if (count($blocks->unreadable) > 0) {
                $notes[] = BlocksCheck::unreadable($blocks->unreadable);
            }
            if (count($blocks->conflicts) > 0) {
                $notes[] = BlocksCheck::conflicts($blocks->conflicts);
            }
            if (count($blocks->shared) > 0) {
                $notes[] = Finding::breaking(
                    SharedBlocks::of($blocks->shared)->getMessage(),
                    'Without `--copy-shared-blocks`, the blocks are not converted.',
                );
            }
        }

        return new UpgradePlan($config, $rows, $notes, $blocks);
    }

    /**
     * Writes the values in the site's `config/site.php`, from the package's when the
     * site has none, and returns its path.
     *
     * @param  list<ConfigChange>  $changes
     */
    public function writeConfig(Site $site, array $changes): string
    {
        $path = $site->absolute(self::CONFIG_FILE);
        $file = $this->configFile($site);
        foreach ($changes as $change) {
            $file->set($change->key, $change->value);
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $file->code());
        foreach ($changes as $change) {
            $site->config->set('site.'.$change->key, $change->value);
        }

        return $path;
    }

    /**
     * Syncs the media of the JSON data of a model's rows under the `json` handle, then
     * removes the rows without a handle that 1.x wrote for them, and returns how many.
     */
    public function removeMediaPivotRows(Site $site, MediaPivotRows $rows): int
    {
        return $this->walkMediaPivotRows($rows->model, true)['rows'];
    }

    /**
     * The site's config file, or the package's when the site has none.
     */
    protected function configFile(Site $site): ConfigFile
    {
        $path = $site->absolute(self::CONFIG_FILE);
        $code = is_file($path) ? file_get_contents($path) : file_get_contents(__DIR__.'/../../../config/site.php');

        return new ConfigFile(is_string($code) ? $code : '');
    }

    /**
     * The changes that the config file can take: a key whose value isn't a literal
     * (`env(...)`), or under one, is left to the site, and noted.
     *
     * @param  list<ConfigChange>  $changes
     * @param  list<Finding>  $notes
     * @return list<ConfigChange>
     */
    protected function writable(Site $site, array $changes, array &$notes): array
    {
        try {
            $file = $this->configFile($site);
        } catch (RuntimeException $e) {
            $file = null;
            $error = $e->getMessage();
        }

        $writable = [];
        foreach ($changes as $change) {
            try {
                if (is_null($file)) {
                    throw new RuntimeException($error ?? 'config/site.php can\'t be read.');
                }
                $file->set($change->key, $change->value);
                $writable[] = $change;
            } catch (RuntimeException $e) {
                $value = is_bool($change->value) ? ($change->value ? 'true' : 'false') : "'{$change->value}'";
                $notes[] = Finding::todo(
                    "`site.{$change->key}` can't be written in config/site.php: ".$e->getMessage(),
                    "Set `site.{$change->key}` to `{$value}` yourself. {$change->reason}",
                    $change->locations,
                );
            }
        }

        return $writable;
    }

    /**
     * The modules the site uses and that are off. A module whose packages are missing
     * stays off, since the site wouldn't boot: it is noted instead.
     *
     * @param  array<string, list<string>>  $usage  `ModuleUsage::of()`
     * @param  list<Finding>  $notes
     * @return list<ConfigChange>
     */
    protected function modules(Site $site, array $usage, array &$notes): array
    {
        $changes = [];
        foreach ($usage as $module => $locations) {
            if (in_array($module, RemovedModulesCheck::MODULES, true) || ! array_key_exists($module, ServiceProvider::MODULES) || $site->moduleEnabled($module)) {
                continue;
            }

            $missing = [];
            foreach (ServiceProvider::MODULES[$module] as $class => $package) {
                if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
                    $missing[] = $package;
                }
            }
            if (count($missing) > 0) {
                $missing = array_values(array_unique($missing));
                $notes[] = Finding::todo(
                    "The site uses the `{$module}` module, which needs ".implode(', ', $missing).': it stays off, since the site would not boot without them.',
                    'composer require '.implode(' ', array_map(fn (string $package) => str_replace(' ', ':', $package), $missing)).', then run `folklore:upgrade` again.',
                    $locations,
                );

                continue;
            }

            $changes[] = new ConfigChange("modules.{$module}", true, "The site uses the `{$module}` module.", $locations);
        }

        return $changes;
    }

    /**
     * The media reference key that the site stores, which its front ends read, and the 1.x
     * URLs of image sizes for a site that serves its images at 1.x URLs only.
     *
     * @param  array<string, list<string>>  $usage  `ModuleUsage::of()`
     * @param  list<Finding>  $notes
     * @return list<ConfigChange>
     */
    protected function medias(Site $site, array $usage = [], array &$notes = []): array
    {
        $changes = [];

        // Every row is read: a reference past the site's `limit` decides it too
        $unreadable = [];
        $stored = (new StoredReferencesCheck)->locations($site, 'medias', $unreadable);
        $keyed = $site->config('site.medias.reference_key', 'media') === 'medias';
        if (count($stored) === 0 && ! $keyed && count($unreadable) > 0) {
            // The rows that can't be read may hold `medias://` references
            $notes[] = Finding::todo(
                'Rows of JSON columns could not be read to look for `medias://` references: `medias.reference_key` is decided without them.',
                'Fix these rows, or their model\'s declarations, and run `folklore:upgrade` again; if they store `medias://` references, set `site.medias.reference_key` to `medias` yourself.',
                array_map(
                    fn (string $location, array $read) => $read['rows'] > 0
                        ? "{$location}: {$read['rows']} rows, {$read['error']}"
                        : "{$location}: {$read['error']}",
                    array_keys($unreadable),
                    $unreadable,
                ),
            );
        }
        if (count($stored) > 0 && ! $keyed) {
            $changes[] = new ConfigChange(
                'medias.reference_key',
                'medias',
                'The site stores `medias://` references (by id), which its front ends read: it keeps writing them.',
                $stored,
            );
        }

        $legacyUrls = isset($usage['medias']) || $site->moduleEnabled('medias') ? (new MediasCheck)->legacyImageUrls($site) : [];
        if (count($legacyUrls) > 0) {
            $changes[] = new ConfigChange(
                'medias.image_urls',
                'legacy',
                'The site serves its images at 1.x URLs, with no 2.x image route: its image sizes keep their 1.x URLs and dimensions.',
                $legacyUrls,
            );
        }

        return $changes;
    }

    /**
     * The rows without a handle that 1.x wrote for the media of the JSON data of the
     * models that 2.0 syncs to `medias_pivot`: those cast with `JsonDataCast` that use
     * laravel-mediatheque 2's `HasMedias`, and declare a `medias` relation that the cast
     * syncs. Only the rows of the media that a row's JSON references are counted: a
     * media attached without a handle by other code stays.
     *
     * @param  array<string, list<string>>  $usage  `ModuleUsage::of()`
     * @param  list<Finding>  $notes
     * @return list<MediaPivotRows>
     */
    protected function mediaPivotRows(Site $site, array $usage, array &$notes): array
    {
        $models = $site->models();
        if (isset($usage['pages']) || $site->moduleEnabled('pages')) {
            foreach (self::PAGES_MODELS as $class) {
                if ($site->loads($class)) {
                    $models[] = $class;
                }
            }
        }

        $references = new StoredReferencesCheck;
        $rows = [];
        foreach (array_values(array_unique($models)) as $class) {
            $model = new $class;
            if (! in_array(self::HAS_MEDIAS, class_uses_recursive($model), true)
                || ! in_array(JsonDataCast::class, $references->jsonAttributes($model), true)
                || ! method_exists($model, 'medias')) {
                continue;
            }

            try {
                $relation = $model->medias();
                if (! $relation instanceof MorphToMany) {
                    continue;
                }
                $key = $relation->getTable().'|'.$relation->getMorphClass();
                if (isset($rows[$key])) {
                    continue;
                }
                $found = $this->walkMediaPivotRows($class, false);
                $rows[$key] = new MediaPivotRows($class, $relation->getTable(), $relation->getMorphType(), $relation->getMorphClass(), $found['rows'], $found['models']);
            } catch (Throwable $e) {
                $notes[] = Finding::info("The rows of `medias_pivot` of `{$class}` could not be read: ".$e->getMessage());
            }
        }

        foreach ($site->files() as $file) {
            if (! $site->fileReferences($file, self::HAS_MEDIAS) && ! $site->fileReferences($file, self::LEGACY_HAS_MEDIAS)) {
                continue;
            }
            $class = $file->declaredClass();
            if (! is_null($class) && ! $site->loads($class)) {
                $notes[] = Finding::todo(
                    "`{$class}` uses `HasMedias` and doesn't load: its rows of `medias_pivot` without a handle were not looked at.",
                    'Fix it (the Rector rules move it to `Folklore\\Mediatheque\\Concerns\\HasMedias`), then run `folklore:upgrade` again.',
                    [$file->path],
                );
            }
        }

        return array_values($rows);
    }

    /**
     * Converts the JSON of the models that hold blocks (decisions/0023, 0026): the pages
     * model and the site's models whose schema declares `Json::blocks()`. Each `block://`
     * or `blocks://` reference at their paths, at every level, where the schema of each type
     * declares blocks, becomes the block's object, from its row of `blocks` (its id, as a
     * string, its type, its handle and its data, where an `id`, a `type` or a `handle` that
     * differs from the row's is kept under `legacy_id`, `legacy_type` or `legacy_handle`,
     * `keptKeys()`), and a page's `parent://` becomes `page://`.
     * Soft-deleted records are converted too. Then the relations of each record are synced:
     * the media of its blocks, under the `json` handle. A record's JSON and its relations are
     * written in one transaction, and a record whose relations aren't synced, as when an
     * earlier run stopped, is synced again. Without `$write`, only counts.
     *
     * A record that references a block whose data can't be read is left as it is. A block
     * referenced more than once, or referenced where a copy of it was converted before, would
     * be copied into each record: with `$write`, it refuses (`SharedBlocks`) unless
     * `$copyShared`. Null when no model holds blocks.
     *
     * @throws SharedBlocks
     * @throws InvalidBlockSchema When the schema of a model can't be read.
     */
    public function convertBlocks(Site $site, bool $write, bool $copyShared = false): ?BlocksConversion
    {
        $owners = BlockOwner::all($site);
        if (count($owners) === 0) {
            return null;
        }
        if ($write && ! $copyShared) {
            $shared = $this->convertBlocks($site, false)->shared ?? [];
            if (count($shared) > 0) {
                throw SharedBlocks::of($shared);
            }
        }

        $connection = self::blocksConnection($site, $owners);
        $withBlocks = $connection->getSchemaBuilder()->hasTable('blocks');
        $conversions = [];
        $found = ['copies' => [], 'pending' => [], 'unreadable' => [], 'conflicts' => []];
        $tables = ['blocks'];
        foreach ($owners as $owner) {
            $model = new $owner->model;
            if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
                continue;
            }
            $tables[] = $model->getTable();
            $conversions[] = $this->convertModelBlocks($owner, $connection, $withBlocks, $write, $found);
        }
        if (count($conversions) === 0) {
            return null;
        }

        $leftByOwner = [];
        if ($connection->getSchemaBuilder()->hasTable('blocks_pivot')) {
            // The rows of the converted blocks, under a model that holds blocks or a block
            $tablesByType = [];
            $copies = $found['copies'];
            $connection->table('blocks_pivot')->select(['block_id', 'blockable_type'])->orderBy('block_id')->orderBy('blockable_type')->orderBy('blockable_id')->lazy(self::CHUNK)
                ->each(function (object $row) use ($tables, $copies, &$tablesByType, &$leftByOwner) {
                    $type = is_string($row->blockable_type ?? null) ? $row->blockable_type : '';
                    $id = $row->block_id ?? null;
                    $table = $tablesByType[$type] ??= BlockOwner::morphTable($type) ?? '';
                    if ((is_int($id) || is_string($id)) && isset($copies[(int) $id]) && in_array($table, $tables, true)) {
                        return;
                    }
                    $leftByOwner[$type] = ($leftByOwner[$type] ?? 0) + 1;
                });
            ksort($leftByOwner);
        }

        $pages = null;
        foreach ($conversions as $conversion) {
            if ($owners[0]->pages && $conversion->model === $owners[0]->model) {
                $pages = $conversion;
            }
        }
        $unreadable = array_keys($found['unreadable']);
        sort($unreadable);
        ksort($found['conflicts']);

        return new BlocksConversion(
            ($pages ?? $conversions[0])->model,
            $pages->records ?? 0,
            array_sum(array_map(fn (ModelBlocksConversion $conversion) => $conversion->blocks(), $conversions)),
            array_sum(array_map(fn (ModelBlocksConversion $conversion) => $conversion->parents, $conversions)),
            array_sum(array_map(fn (ModelBlocksConversion $conversion) => $conversion->missing(), $conversions)),
            array_sum($leftByOwner),
            $conversions,
            $leftByOwner,
            // Copied more than once, and not only by an earlier conversion
            array_filter($found['copies'], fn (int $count, int $id) => $count > 1 && isset($found['pending'][$id]), ARRAY_FILTER_USE_BOTH),
            array_sum(array_map(fn (ModelBlocksConversion $conversion) => $conversion->circular(), $conversions)),
            $unreadable,
            $found['conflicts'],
        );
    }

    /**
     * The connection of `blocks` and `blocks_pivot`: the one of the pages model, or of the
     * first model that holds blocks, as their rows were written with them; the default one
     * without such a model. `--check` reads them there too.
     *
     * @param  list<BlockOwner>  $owners
     */
    public static function blocksConnection(Site $site, array $owners): Connection
    {
        foreach ($owners as $owner) {
            return (new $owner->model)->getConnection();
        }
        $connection = $site->db->connection();
        if (! $connection instanceof Connection) {
            throw new RuntimeException('The default database connection is not a connection of Laravel.');
        }

        return $connection;
    }

    /**
     * Converts the blocks of one model, in its raw rows, deleted ones included.
     *
     * @param  array{copies: array<int, int>, pending: array<int, true>, unreadable: array<int, true>, conflicts: array<int, array<string, string>>}  $found  How many times each block is in a record, converted before or now, the blocks referenced, the blocks whose data can't be read, and the keys of their data kept under another key (`keptKeys()`), by id.
     */
    protected function convertModelBlocks(BlockOwner $owner, ConnectionInterface $connection, bool $withBlocks, bool $write, array &$found): ModelBlocksConversion
    {
        $class = $owner->model;
        $model = new $class;
        $key = $model->getKeyName();
        $records = 0;
        $parents = 0;
        $relations = 0;
        $skipped = 0;
        $empty = ['blocks' => 0, 'missing' => 0, 'circular' => 0];
        $counts = array_fill_keys(array_keys($owner->fullPaths()), $empty);
        $modelConnection = $model->getConnection();

        $modelConnection->table($model->getTable())->orderBy($key)->chunkById(self::CHUNK, function ($rows) use ($owner, $connection, $modelConnection, $model, $class, $key, $write, $withBlocks, $empty, &$counts, &$found, &$records, &$parents, &$relations, &$skipped) {
            $ids = [];
            foreach ($rows as $row) {
                $ids[] = $row->{$key};
            }
            $loaded = $class::query()->withoutGlobalScopes()->whereIn($key, $ids)->get()->keyBy($key);

            foreach ($rows as $row) {
                // What the record holds, kept only when it is converted
                $recordCounts = array_fill_keys(array_keys($owner->fullPaths()), $empty);
                $record = ['copies' => [], 'pending' => [], 'unreadable' => [], 'conflicts' => []];
                $updates = [];
                $rewrittenParent = false;
                foreach ($owner->paths as $attribute => $paths) {
                    $data = is_string($row->{$attribute} ?? null) ? self::decodeJson($row->{$attribute}) : null;
                    if (! is_array($data)) {
                        continue;
                    }
                    $changed = false;
                    if ($withBlocks) {
                        foreach ($paths as $path => $list) {
                            $pathCounts = &$recordCounts[$attribute.'.'.$path];
                            $data = BlockPaths::map($data, $path, function (array $blocks) use ($connection, $list, &$pathCounts, &$record, &$changed): array {
                                return $this->inlineBlocks($connection, $blocks, $list, [], $pathCounts, $record, $changed);
                            });
                            unset($pathCounts);
                        }
                    }
                    if ($owner->pages && $attribute === 'data' && is_string($data['parent'] ?? null) && preg_match('#^parent://(.+)$#', $data['parent'], $matches) === 1) {
                        $data['parent'] = 'page://'.$matches[1];
                        $rewrittenParent = true;
                        $changed = true;
                    }
                    if ($changed) {
                        $updates[$attribute] = self::encodeJson($data);
                    }
                }

                if (count($record['unreadable']) > 0) {
                    // Rather than an empty block: the record waits for its blocks to be repaired
                    $found['unreadable'] += $record['unreadable'];
                    $skipped++;

                    continue;
                }
                foreach ($recordCounts as $path => $pathCounts) {
                    $counts[$path] = [
                        'blocks' => ($counts[$path]['blocks'] ?? 0) + $pathCounts['blocks'],
                        'missing' => ($counts[$path]['missing'] ?? 0) + $pathCounts['missing'],
                        'circular' => ($counts[$path]['circular'] ?? 0) + $pathCounts['circular'],
                    ];
                }
                foreach ($record['copies'] as $id => $count) {
                    $found['copies'][$id] = ($found['copies'][$id] ?? 0) + $count;
                }
                $found['pending'] += $record['pending'];
                $found['conflicts'] += $record['conflicts'];
                $parents += $rewrittenParent ? 1 : 0;
                $records += count($updates) > 0 ? 1 : 0;

                $rowKey = $row->{$key} ?? null;
                $instance = is_int($rowKey) || is_string($rowKey) ? $loaded->get($rowKey) : null;
                if ($instance instanceof Model && count($updates) > 0) {
                    $instance->setRawAttributes([...$instance->getAttributes(), ...$updates], true);
                }
                $syncs = $instance instanceof Model && self::relationsChange($instance);
                $relations += $syncs ? 1 : 0;
                if ($write && (count($updates) > 0 || $syncs)) {
                    $modelConnection->transaction(function () use ($modelConnection, $model, $key, $row, $updates, $instance) {
                        if (count($updates) > 0) {
                            $modelConnection->table($model->getTable())->where($key, $row->{$key})->update($updates);
                        }
                        if ($instance instanceof Model) {
                            JsonDataCast::syncRelations($instance);
                        }
                    });
                }
            }
        }, $key);

        return new ModelBlocksConversion($class, $records, $counts, $parents, $relations, $skipped);
    }

    /**
     * Whether syncing the relations of a record would change them.
     */
    protected static function relationsChange(Model $record): bool
    {
        foreach (JsonDataCast::syncRelations($record, null, true) ?? [] as $plan) {
            if (($plan['changed'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The blocks of a list, with each `block://` or `blocks://` reference replaced by the
     * block's object, and the blocks of each block, where the schema of its type declares
     * them (its `blocks` for a type the site doesn't have). A reference to a block that
     * doesn't exist, or to one of its own parents, is left out; one to a block whose data
     * can't be read stays, and is noted.
     *
     * @param  array<array-key, mixed>  $items
     * @param  list<int>  $ancestors
     * @param  array{blocks: int, missing: int, circular: int}  $counts
     * @param  array{copies: array<int, int>, pending: array<int, true>, unreadable: array<int, true>, conflicts: array<int, array<string, string>>}  $record
     * @return list<mixed>
     */
    protected function inlineBlocks(ConnectionInterface $connection, array $items, BlocksType $list, array $ancestors, array &$counts, array &$record, bool &$changed): array
    {
        $blocks = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                // A block converted before: its row is covered, and its copy counted
                $converted = $item['id'] ?? null;
                if (is_int($converted) || (is_string($converted) && ctype_digit($converted))) {
                    $record['copies'][(int) $converted] = ($record['copies'][(int) $converted] ?? 0) + 1;
                }
                $blocks[] = $this->inlineNested($connection, $item, $list, $ancestors, $counts, $record, $changed);

                continue;
            }
            $id = self::blockReference($item);
            if (is_null($id)) {
                $blocks[] = $item;

                continue;
            }

            if (in_array($id, $ancestors, true)) {
                $counts['circular']++;
                $changed = true;

                continue;
            }
            $row = $connection->table('blocks')->where('id', $id)->first();
            if (is_null($row)) {
                $counts['missing']++;
                $changed = true;

                continue;
            }
            $data = self::blockData($row->data ?? null);
            if (is_null($data)) {
                $record['unreadable'][$id] = true;
                $blocks[] = $item;

                continue;
            }
            $changed = true;
            $kept = self::keptKeys($id, $row->type ?? null, $row->handle ?? null, $data);
            if (count($kept) > 0) {
                $record['conflicts'][$id] = $kept;
            }
            $block = self::blockObject($id, $row->type ?? null, $row->handle ?? null, $data);
            $block = $this->inlineNested($connection, $block, $list, [...$ancestors, $id], $counts, $record, $changed);
            $counts['blocks']++;
            $record['copies'][$id] = ($record['copies'][$id] ?? 0) + 1;
            $record['pending'][$id] = true;
            $blocks[] = $block;
        }

        return $blocks;
    }

    /**
     * The object of a block from its row of `blocks`: its id, as a string, its type (`block`
     * without one) and its handle, from the row, then its data. A value of `id`, `type` or
     * `handle` in the data that differs from the row's is kept under another key
     * (`keptKeys()`) rather than lost.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function blockObject(int $id, mixed $type, mixed $handle, array $data): array
    {
        $block = ['id' => (string) $id, 'type' => self::blockType($type)];
        if (is_string($handle) && $handle !== '') {
            $block['handle'] = $handle;
        }
        foreach (self::keptKeys($id, $type, $handle, $data) as $key => $under) {
            $data[$under] = $data[$key];
        }
        unset($data['id'], $data['type'], $data['handle']);

        return [...$block, ...$data];
    }

    /**
     * The keys of a block's data whose value the conversion would replace with a different
     * one from its row (`id`, `type`, `handle`), with the key each value is kept under:
     * `legacy_id`, `legacy_type` or `legacy_handle`, or with a suffix (`legacy_id_2`, …)
     * when the data already has that key. A value that is null or empty, or equal to the
     * row's (`"12"` for the id 12), is not kept.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    public static function keptKeys(int $id, mixed $type, mixed $handle, array $data): array
    {
        $row = [
            'id' => (string) $id,
            'type' => self::blockType($type),
            'handle' => is_string($handle) && $handle !== '' ? $handle : null,
        ];
        $kept = [];
        foreach ($row as $key => $value) {
            $own = $data[$key] ?? null;
            if (is_null($own) || $own === '' || ((is_string($own) || is_int($own)) && (string) $own === $value)) {
                continue;
            }
            $under = 'legacy_'.$key;
            for ($suffix = 2; array_key_exists($under, $data); $suffix++) {
                $under = "legacy_{$key}_{$suffix}";
            }
            $kept[$key] = $under;
        }

        return $kept;
    }

    /**
     * The type of a block from its row: `block` without one.
     */
    public static function blockType(mixed $type): string
    {
        return is_string($type) && $type !== '' ? $type : 'block';
    }

    /**
     * The blocks of a block converted, at the paths where the schema of its type in the list
     * declares blocks, under any key (`columns.*.items`), or at `blocks` for a type the list
     * doesn't offer.
     *
     * @param  array<array-key, mixed>  $block
     * @param  list<int>  $ancestors
     * @param  array{blocks: int, missing: int, circular: int}  $counts
     * @param  array{copies: array<int, int>, pending: array<int, true>, unreadable: array<int, true>, conflicts: array<int, array<string, string>>}  $record
     * @return array<array-key, mixed>
     */
    protected function inlineNested(ConnectionInterface $connection, array $block, BlocksType $list, array $ancestors, array &$counts, array &$record, bool &$changed): array
    {
        foreach (self::nestedLists($block, $list) as $path => $nested) {
            $block = BlockPaths::map($block, $path, function (array $items) use ($connection, $nested, $ancestors, &$counts, &$record, &$changed): array {
                return $this->inlineBlocks($connection, $items, $nested, $ancestors, $counts, $record, $changed);
            });
        }

        return $block;
    }

    /**
     * The lists of blocks of a block, by path within it: where the schema of its type in the
     * list declares them, or `blocks` for a type the list doesn't offer.
     *
     * @param  array<array-key, mixed>  $block
     * @return array<string, BlocksType>
     */
    public static function nestedLists(array $block, BlocksType $list): array
    {
        $type = $block['type'] ?? null;
        $union = $list->getOf();
        $variant = is_string($type) && $union instanceof UnionType ? $union->getVariant($type) : null;

        return is_null($variant) ? ['blocks' => $list] : BlockPaths::in($variant);
    }

    /**
     * The data of a row of `blocks`: none for an empty one, decoded twice when it was
     * encoded twice, and null when it can't be read (a truncated JSON, a scalar).
     *
     * @return array<array-key, mixed>|null
     */
    public static function blockData(mixed $raw): ?array
    {
        if (is_null($raw) || $raw === '') {
            return [];
        }
        $data = is_string($raw) ? self::decodeJson($raw) : null;
        if (is_string($data)) {
            $data = self::decodeJson($data);
        }
        if ($data instanceof stdClass) {
            return [];
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Decodes JSON into arrays, but for empty objects, which stay objects so that they are
     * written back as `{}`. Null when it can't be read.
     */
    public static function decodeJson(string $json): mixed
    {
        try {
            return self::arrays(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function encodeJson(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            if (count($properties) === 0) {
                return $value;
            }
            $value = $properties;
        }
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => self::arrays($item), $value);
        }

        return $value;
    }

    /**
     * The id of the row of `blocks` that a value refers to (`block://12`, `blocks://12`).
     */
    public static function blockReference(mixed $value): ?int
    {
        return is_string($value) && preg_match('#^blocks?://(\d+)$#', $value, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * Reads the rows of a model, in chunks, for the media that their JSON data references
     * through a `medias` relation that the cast syncs, and the rows of `medias_pivot`
     * without a handle of those media. With `$write`, syncs the media under the `json`
     * handle first, then removes those rows, so that the media stay used.
     *
     * @param  class-string<Model>  $class
     * @return array{models: int, rows: int}
     */
    protected function walkMediaPivotRows(string $class, bool $write): array
    {
        $models = 0;
        $rows = 0;
        (new $class)->newQueryWithoutScopes()->chunkById(self::CHUNK, function (Collection $chunk) use ($write, &$models, &$rows) {
            foreach ($chunk as $model) {
                $plan = JsonDataCast::syncRelations($model, null, true)['medias'] ?? null;
                // A relation with its own `sync` callback isn't synced under the handle
                $sync = $plan['relation']['sync'] ?? true;
                if (is_null($plan) || $sync !== true || ! method_exists($model, 'medias')) {
                    continue;
                }
                $ids = [];
                foreach ($plan['ids'] as $id) {
                    if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                        $ids[] = (int) $id;
                    }
                }
                $relation = $model->medias();
                if (count($ids) === 0 || ! $relation instanceof MorphToMany) {
                    continue;
                }

                $query = fn () => $relation->newPivotStatement()
                    ->where($relation->getMorphType(), $relation->getMorphClass())
                    ->where($relation->getForeignPivotKeyName(), $model->getAttribute($relation->getParentKeyName()))
                    ->whereIn($relation->getRelatedPivotKeyName(), $ids)
                    ->whereNull('handle');
                $count = $query()->count();
                if ($count === 0) {
                    continue;
                }
                $models++;
                $rows += $count;
                if ($write) {
                    $model->getConnection()->transaction(function () use ($model, $ids, $query) {
                        // As `MediaUsagesSync` does when the model is saved
                        if (method_exists($model, 'syncMedias')) {
                            $model->syncMedias([MediaUsagesSync::HANDLE => $ids]);
                        }
                        $query()->delete();
                    });
                }
            }
        });

        return ['models' => $models, 'rows' => $rows];
    }
}
