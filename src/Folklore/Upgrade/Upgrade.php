<?php

namespace Folklore\Upgrade;

use Folklore\Eloquent\MediaUsagesSync;
use Folklore\JsonData\JsonDataCast;
use Folklore\Pages\BlockPaths;
use Folklore\Pages\InvalidBlockSchema;
use Folklore\ServiceProvider;
use Folklore\Upgrade\Checks\BlocksCheck;
use Folklore\Upgrade\Checks\MediasCheck;
use Folklore\Upgrade\Checks\RemovedModulesCheck;
use Folklore\Upgrade\Checks\StoredReferencesCheck;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use RuntimeException;
use Throwable;

/**
 * What `folklore:upgrade` changes in a 1.1 site (docs/upgrade.md, step 4): the modules
 * it uses and the media reference key it stores, in `config/site.php`, and the rows of
 * `medias_pivot` that 1.x wrote without a handle for JSON references.
 */
class Upgrade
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

    public function plan(Site $site): UpgradePlan
    {
        $notes = [];
        $usage = ModuleUsage::of($site);
        $config = $this->writable($site, [...$this->modules($site, $usage, $notes), ...$this->medias($site, $usage)], $notes);
        $rows = $this->mediaPivotRows($site, $usage, $notes);
        $blocks = $this->convertBlocks($site, false);
        if (is_null($blocks)) {
            foreach ((new BlocksCheck)->check($site) as $finding) {
                $notes[] = $finding;
            }
        } else {
            if ($blocks->left > 0) {
                $notes[] = Finding::todo(
                    "{$blocks->left} rows of `blocks_pivot` link blocks that no converted record references, or blocks of models that don't declare blocks: they aren't converted, and `blocks` and `blocks_pivot` stay.",
                    'Declare the blocks of these models with `Json::blocks()` in their `jsonDataSchema()`, then run `folklore:upgrade` again; `folklore:upgrade --check` details them (decisions/0026).',
                    array_map(fn (string $type, int $count) => "{$type}: {$count} rows", array_keys($blocks->leftByOwner), $blocks->leftByOwner),
                );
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
     * @return list<ConfigChange>
     */
    protected function medias(Site $site, array $usage = []): array
    {
        $changes = [];

        $stored = (new StoredReferencesCheck)->keys($site)['medias'] ?? [];
        if (count($stored) > 0 && $site->config('site.medias.reference_key', 'media') !== 'medias') {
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
     * or `blocks://` reference at their paths, at every
     * level, becomes the block's object, from its row of `blocks` (its id, as a string, its
     * type, its handle and its data), and a page's `parent://` becomes `page://`. Soft-deleted
     * records are converted too. Then the relations of each record are synced: the media of
     * its blocks, under the `json` handle. Without `$write`, only counts.
     *
     * A block referenced more than once would be copied into each record: with `$write`,
     * it refuses (`SharedBlocks`) unless `$copyShared`. Null when no model holds blocks.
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

        $conversions = [];
        $referenced = [];
        $tables = ['blocks'];
        $connection = null;
        foreach ($owners as $owner) {
            $model = new $owner->model;
            $ownerConnection = $model->getConnection();
            $schema = $ownerConnection->getSchemaBuilder();
            if (! $schema->hasTable($model->getTable())) {
                continue;
            }
            $connection ??= $ownerConnection;
            $tables[] = $model->getTable();
            $conversions[] = $this->convertModelBlocks($owner, $ownerConnection, $schema->hasTable('blocks'), $write, $referenced);
        }
        if (count($conversions) === 0 || is_null($connection)) {
            return null;
        }

        $leftByOwner = [];
        if ($connection->getSchemaBuilder()->hasTable('blocks_pivot')) {
            // The rows of the converted blocks, under a model that holds blocks or a block
            $tablesByType = [];
            $connection->table('blocks_pivot')->select(['block_id', 'blockable_type'])->orderBy('block_id')->orderBy('blockable_type')->orderBy('blockable_id')->lazy(self::CHUNK)
                ->each(function (object $row) use ($tables, $referenced, &$tablesByType, &$leftByOwner) {
                    $type = is_string($row->blockable_type ?? null) ? $row->blockable_type : '';
                    $id = $row->block_id ?? null;
                    $table = $tablesByType[$type] ??= BlockOwner::morphTable($type) ?? '';
                    if ((is_int($id) || is_string($id)) && isset($referenced[(int) $id]) && in_array($table, $tables, true)) {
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

        return new BlocksConversion(
            ($pages ?? $conversions[0])->model,
            $pages->records ?? 0,
            array_sum(array_map(fn (ModelBlocksConversion $conversion) => $conversion->blocks(), $conversions)),
            array_sum(array_map(fn (ModelBlocksConversion $conversion) => $conversion->parents, $conversions)),
            array_sum(array_map(fn (ModelBlocksConversion $conversion) => $conversion->missing(), $conversions)),
            array_sum($leftByOwner),
            $conversions,
            $leftByOwner,
            array_filter($referenced, fn (int $count) => $count > 1),
        );
    }

    /**
     * Converts the blocks of one model, in its raw rows, deleted ones included.
     *
     * @param  array<int, int>  $referenced  How many times each block is put into a record, by id.
     */
    protected function convertModelBlocks(BlockOwner $owner, ConnectionInterface $connection, bool $withBlocks, bool $write, array &$referenced): ModelBlocksConversion
    {
        $class = $owner->model;
        $model = new $class;
        $key = $model->getKeyName();
        $records = 0;
        $parents = 0;
        $counts = array_fill_keys(array_keys($owner->fullPaths()), ['blocks' => 0, 'missing' => 0]);

        $connection->table($model->getTable())->orderBy($key)->chunkById(self::CHUNK, function ($rows) use ($owner, $connection, $model, $class, $key, $write, $withBlocks, &$counts, &$referenced, &$records, &$parents) {
            foreach ($rows as $row) {
                $updates = [];
                foreach ($owner->paths as $attribute => $paths) {
                    $data = is_string($row->{$attribute} ?? null) ? json_decode($row->{$attribute}, true) : null;
                    if (! is_array($data)) {
                        continue;
                    }
                    $changed = false;
                    if ($withBlocks) {
                        foreach (array_keys($paths) as $path) {
                            $pathCounts = &$counts[$attribute.'.'.$path];
                            $data = BlockPaths::map($data, $path, function (array $blocks) use ($connection, &$pathCounts, &$referenced, &$changed): array {
                                return $this->inlineBlocks($connection, $blocks, [], $pathCounts, $referenced, $changed);
                            });
                            unset($pathCounts);
                        }
                    }
                    if ($owner->pages && $attribute === 'data' && is_string($data['parent'] ?? null) && preg_match('#^parent://(.+)$#', $data['parent'], $matches) === 1) {
                        $data['parent'] = 'page://'.$matches[1];
                        $parents++;
                        $changed = true;
                    }
                    if ($changed) {
                        $updates[$attribute] = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    }
                }
                if (count($updates) === 0) {
                    continue;
                }
                $records++;
                if ($write) {
                    $connection->table($model->getTable())->where($key, $row->{$key})->update($updates);
                    $record = $class::query()->withoutGlobalScopes()->find($row->{$key});
                    if ($record instanceof Model) {
                        JsonDataCast::syncRelations($record);
                    }
                }
            }
        }, $key);

        return new ModelBlocksConversion($class, $records, $counts, $parents);
    }

    /**
     * The blocks of a list, with each `block://` or `blocks://` reference replaced by the
     * block's object. A reference to a block that doesn't exist, or to one of its own
     * parents, is left out.
     *
     * @param  array<array-key, mixed>  $items
     * @param  list<int>  $ancestors
     * @param  array{blocks: int, missing: int}  $counts
     * @param  array<int, int>  $referenced  How many times each block is put into a record, by id; 0 for a block converted before.
     * @return list<mixed>
     */
    protected function inlineBlocks(ConnectionInterface $connection, array $items, array $ancestors, array &$counts, array &$referenced, bool &$changed): array
    {
        $blocks = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                // A block converted before: its row is covered, and isn't counted again
                $converted = $item['id'] ?? null;
                if ((is_int($converted) || (is_string($converted) && ctype_digit($converted))) && ! array_key_exists((int) $converted, $referenced)) {
                    $referenced[(int) $converted] = 0;
                }
                if (is_array($item['blocks'] ?? null)) {
                    $item['blocks'] = $this->inlineBlocks($connection, $item['blocks'], $ancestors, $counts, $referenced, $changed);
                }
                $blocks[] = $item;

                continue;
            }
            $id = self::blockReference($item);
            if (is_null($id)) {
                $blocks[] = $item;

                continue;
            }

            $changed = true;
            $row = in_array($id, $ancestors, true) ? null : $connection->table('blocks')->where('id', $id)->first();
            if (is_null($row)) {
                $counts['missing']++;

                continue;
            }
            $data = is_string($row->data ?? null) ? json_decode($row->data, true) : null;
            $data = is_array($data) ? $data : [];
            unset($data['id'], $data['type'], $data['handle']);
            $type = $row->type ?? null;
            $block = ['id' => (string) $id, 'type' => is_string($type) && $type !== '' ? $type : 'block'];
            if (is_string($row->handle ?? null) && $row->handle !== '') {
                $block['handle'] = $row->handle;
            }
            $block = [...$block, ...$data];
            if (is_array($block['blocks'] ?? null)) {
                $block['blocks'] = $this->inlineBlocks($connection, $block['blocks'], [...$ancestors, $id], $counts, $referenced, $changed);
            }
            $counts['blocks']++;
            $referenced[$id] = ($referenced[$id] ?? 0) + 1;
            $blocks[] = $block;
        }

        return $blocks;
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
