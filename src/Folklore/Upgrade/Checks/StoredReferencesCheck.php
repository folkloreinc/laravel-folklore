<?php

namespace Folklore\Upgrade\Checks;

use Folklore\Eloquent\JsonDataCast as LegacyJsonDataCast;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\PathPattern;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\Site;
use Folklore\Upgrade\Upgrade;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * The `scheme://id` references stored in the JSON attributes of the site's models, read
 * from the database: their paths and keys, whether 2.0 maps their keys, and whether
 * their identifiers match the model and column that the key maps to. A site that wrote
 * `media://12`, by id, sees here that 2.0 reads `media://` by uid.
 *
 * @internal
 */
final class StoredReferencesCheck implements Check
{
    /**
     * How many identifiers of a key are looked up in its model.
     */
    public const SAMPLE = 200;

    /**
     * The plain casts of JSON attributes.
     *
     * @var list<string>
     */
    public const JSON_CASTS = ['json', 'array', 'object', 'collection', AsArrayObject::class, AsCollection::class];

    public function title(): string
    {
        return 'Stored JSON references';
    }

    public function check(Site $site): iterable
    {
        $models = $site->models();
        foreach ($site->loader->errors() as $class => $error) {
            yield Finding::todo(
                "`{$class}` doesn't load in 2.0, so its JSON data wasn't read: {$error}",
                'Fix the class, then run the check again, or pass the model with --model.',
            );
        }
        if (count($models) === 0) {
            yield Finding::info('No model was found to read: pass them with --model.');

            return;
        }

        /** @var array<string, list<string>> $identifiers */
        $identifiers = [];
        /** @var array<string, list<string>> $locations */
        $locations = [];
        // The columns that hold each key, as `table.column`, and whether a model casts them
        // with `JsonDataCast`: the rewrite of references by id depends on it
        /** @var array<string, array<string, bool>> $columns */
        $columns = [];
        foreach ($models as $class) {
            try {
                $model = new $class;
                $attributes = $this->jsonAttributes($model);
            } catch (Throwable $e) {
                yield Finding::info("`{$class}` could not be made: ".$e->getMessage());

                continue;
            }
            foreach ($attributes as $attribute => $cast) {
                try {
                    ['declared' => $references, 'undeclared' => $undeclared, 'declares' => $declares] = $this->read($model, $attribute, $cast !== null, $site->limit);
                } catch (Throwable $e) {
                    yield Finding::info("`{$class}::{$attribute}` could not be read: ".$e->getMessage());

                    continue;
                }

                if (count($references) > 0) {
                    $paths = [];
                    foreach ($references as $path => $keys) {
                        foreach ($keys as $key => $found) {
                            $paths[] = "{$attribute}.{$path} → {$key}:// ({$found['count']})";
                            $identifiers[$key] = array_slice(array_values(array_unique([...$identifiers[$key] ?? [], ...$found['identifiers']])), 0, self::SAMPLE);
                            $locations[$key][] = "{$class}::{$attribute}";
                            $table = "{$model->getTable()}.{$attribute}";
                            $columns[$key][$table] = ($columns[$key][$table] ?? false) || $cast !== null;
                        }
                    }

                    if ($cast === null) {
                        yield Finding::todo(
                            "`{$class}::{$attribute}` holds references that the cast doesn't know: it isn't cast with `JsonDataCast`, so the site's own code writes and syncs them.",
                            'Cast it with `JsonDataCast` and declare these paths, with their keys, in `getJsonDataRelations()` or `jsonDataSchema()`.',
                            $paths,
                        );
                    } else {
                        yield Finding::info("`{$class}::{$attribute}` is cast with `JsonDataCast` and holds references.", null, $paths);
                    }
                }

                if (count($undeclared) > 0) {
                    yield $this->undeclared($class, $attribute, $undeclared, $declares);
                }
            }
        }

        foreach ($identifiers as $key => $sample) {
            yield from $this->checkKey($site, $key, $sample, array_values(array_unique($locations[$key] ?? [])), $columns[$key] ?? []);
        }

        if (isset($identifiers['medias']) && $site->config('site.medias.reference_key', 'media') !== 'medias') {
            yield Finding::todo(
                'The site stores `medias://` references, and 2.0 writes `media://` by default.',
                'Set `site.medias.reference_key` to `medias`, so that the site keeps writing what its front ends read.',
            );
        }
    }

    /**
     * The keys of the references stored in the JSON attributes of the site's models, each
     * with the models and attributes that hold them (`App\Models\Page::data`), in the
     * site's `limit` of rows. The attributes that can't be read are left out, and so are
     * the strings at the paths that an attribute cast with `JsonDataCast` doesn't declare.
     *
     * @return array<string, list<string>>
     */
    public function keys(Site $site): array
    {
        $keys = [];
        foreach ($site->models() as $class) {
            $model = new $class;
            foreach ($this->jsonAttributes($model) as $attribute => $cast) {
                try {
                    $references = $this->read($model, $attribute, $cast !== null, $site->limit)['declared'];
                } catch (Throwable) {
                    continue;
                }
                foreach ($references as $found) {
                    foreach (array_keys($found) as $key) {
                        $keys[$key][] = "{$class}::{$attribute}";
                    }
                }
            }
        }

        return array_map(fn (array $locations) => array_values(array_unique($locations)), $keys);
    }

    /**
     * The models and attributes (`App\Models\Page::data`) whose stored JSON holds a
     * reference of a key, read from every row, whatever the site's `limit`: the decisions
     * of `folklore:upgrade` don't rest on a sample. An attribute is read until its first
     * reference of the key, in chunks of `Upgrade::CHUNK` rows. A row that can't be read is
     * skipped, and the rows after it are read; the rows and attributes that can't be read
     * are given in `$unreadable`, by attribute, with how many rows and the first error, and
     * so are the strings at the paths that an attribute cast with `JsonDataCast` doesn't
     * declare left out.
     *
     * @param  array<string, array{rows: int, error: string}>  $unreadable
     * @return list<string>
     */
    public function locations(Site $site, string $key, array &$unreadable = []): array
    {
        $locations = [];
        foreach ($site->models() as $class) {
            $model = new $class;
            foreach ($this->jsonAttributes($model) as $attribute => $cast) {
                $location = "{$class}::{$attribute}";
                try {
                    foreach (self::storedValues($model, $attribute, 0) as $value) {
                        $declared = [];
                        $undeclared = [];
                        try {
                            $this->collectValue($model, $attribute, $cast !== null, $value, $declared, $undeclared);
                        } catch (Throwable $e) {
                            $unreadable[$location] ??= ['rows' => 0, 'error' => $e->getMessage()];
                            $unreadable[$location]['rows']++;

                            continue;
                        }
                        if (count(array_filter($declared, fn (array $keys) => isset($keys[$key]))) > 0) {
                            $locations[] = $location;

                            break;
                        }
                    }
                } catch (Throwable $e) {
                    // The column can't be read: its rows after the error are left out
                    $unreadable[$location] ??= ['rows' => 0, 'error' => $e->getMessage()];
                }
            }
        }

        return array_values(array_unique($locations));
    }

    /**
     * Whether 2.0 maps a key, and whether its identifiers match the model it maps to.
     *
     * @param  list<string>  $sample
     * @param  list<string>  $locations
     * @param  array<string, bool>  $columns  The columns that hold the key, as `table.column`, and whether a model casts them with `JsonDataCast`.
     * @return iterable<Finding>
     */
    protected function checkKey(Site $site, string $key, array $sample, array $locations, array $columns = []): iterable
    {
        $target = $this->targets($site)[$key] ?? null;
        if (is_null($target)) {
            $withRelation = array_filter($locations, function (string $location) use ($key) {
                $class = explode('::', $location)[0];

                return method_exists($class, $key);
            });
            $message = "`{$key}://` isn't mapped with `JsonData::map()`: without `enforceMap()`, it falls back to the relation `{$key}()` of its model, as in 1.x";
            $fix = "Map it before turning `enforceMap()` on: `JsonData::map(['{$key}' => Model::class])`.";
            yield count($withRelation) === count($locations)
                ? Finding::info($message.'.', $fix, $locations)
                : Finding::todo($message.', and a model without that relation resolves it to nothing.', $fix, $locations);

            return;
        }

        [$class, $column] = $target;
        $model = new $class;
        $total = count($sample);
        $integers = count(array_filter($sample, fn (string $identifier) => ctype_digit($identifier)));
        // Integers read in another column than the key: ids, where 2.0 reads uids. Without a
        // lookup, all of them are reported, even in a sample that has other identifiers
        $byId = $integers > 0 && $column !== $model->getKeyName();

        if (! $this->hasTable($model)) {
            yield $this->isMediathequeMedia($class)
                ? Finding::todo(
                    "The table `{$model->getTable()}` doesn't exist: the mediatheque isn't installed, so the identifiers of `{$key}://` could not be looked up in `{$class}`.",
                    'Install the mediatheque (`php artisan mediatheque:install`, `php artisan migrate`), or map `media` to the model its identifiers are in, then run `folklore:upgrade --check` again.',
                    $locations,
                )
                : Finding::todo(
                    "The table `{$model->getTable()}` doesn't exist, so the identifiers of `{$key}://` could not be looked up in `{$class}`, which 2.0 maps `{$key}` to.",
                    "Map `{$key}` to the model and column its identifiers are, or create the table.",
                    $locations,
                );
            if ($byId) {
                yield $this->identifiersById($key, $integers, $total, "`{$class}` by `{$column}`", $locations, $columns);
            }

            return;
        }

        if (! $this->hasColumn($model, $column)) {
            yield $this->isMediathequeMedia($class)
                ? Finding::todo(
                    "`{$model->getTable()}` has no `{$column}` column yet: the mediatheque isn't upgraded to 2.0, so the identifiers of `{$key}://` could not be looked up in `{$class}`.",
                    'Upgrade the mediatheque first (`php artisan mediatheque:install --upgrade`, `php artisan migrate`, `php artisan mediatheque:upgrade`), then run `folklore:upgrade --check` again.',
                    $locations,
                )
                : Finding::todo(
                    "`{$model->getTable()}` has no `{$column}` column, so the identifiers of `{$key}://` could not be looked up in `{$class}`, which 2.0 maps `{$key}` to.",
                    "Map `{$key}` to the model and column its identifiers are, or migrate the table.",
                    $locations,
                );
            if ($byId) {
                yield $this->identifiersById($key, $integers, $total, "`{$class}` by `{$column}`", $locations, $columns);
            }

            return;
        }

        // An integer key can't be compared with a uid on every database (PostgreSQL)
        $candidates = $column === $model->getKeyName() && in_array($model->getKeyType(), ['int', 'integer'], true)
            ? array_values(array_filter($sample, fn (string $identifier) => ctype_digit($identifier)))
            : $sample;
        // By id, the integers and the other identifiers are looked up apart: the integers that
        // match nothing are ids, even when other identifiers of the sample match (#227)
        $integerCandidates = array_values(array_filter($candidates, fn (string $identifier) => ctype_digit($identifier)));
        $otherCandidates = array_values(array_filter($candidates, fn (string $identifier) => ! ctype_digit($identifier)));
        try {
            if ($byId) {
                $foundIntegers = $this->countFound($model, $column, $integerCandidates);
                $foundOthers = $this->countFound($model, $column, $otherCandidates);
                $found = $foundIntegers + $foundOthers;
            } else {
                $found = $this->countFound($model, $column, $candidates);
            }
        } catch (Throwable $e) {
            yield Finding::info("The identifiers of `{$key}://` could not be looked up in `{$class}`: ".$e->getMessage());
            if ($byId) {
                yield $this->identifiersById($key, $integers, $total, "`{$class}` by `{$column}`", $locations, $columns);
            }

            return;
        }

        $where = "`{$class}` by `{$column}`";
        if ($byId) {
            $ids = count($integerCandidates) - $foundIntegers;
            if ($ids > 0) {
                yield $this->identifiersById($key, $ids, $total, $where, $locations, $columns);
            }
            $others = count($otherCandidates);
            if ($foundOthers < $others) {
                yield Finding::info(
                    ($others - $foundOthers)." of the {$others} `{$key}://` identifiers read that aren't integers match nothing in {$where}: references to deleted rows, which resolve to null.",
                    null,
                    $locations,
                );
            }

            return;
        }

        if ($found === 0) {
            yield Finding::breaking(
                "None of the {$total} `{$key}://` identifiers read match {$where}, which 2.0 maps `{$key}` to.",
                $this->rewriteFix($key),
                $locations,
            );
        } elseif ($found < $total) {
            yield Finding::info(
                ($total - $found)." of the {$total} `{$key}://` identifiers read match nothing in {$where}: references to deleted rows, which resolve to null.",
                null,
                $locations,
            );
        }
    }

    /**
     * The identifiers of a key that are integers while 2.0 reads them in another column than
     * the key: `media://12`, written by id, where 2.0 reads `media://` by uid. Found without
     * looking them up, for a table that isn't upgraded yet, or that can't be read.
     *
     * @param  list<string>  $locations
     * @param  array<string, bool>  $columns
     */
    protected function identifiersById(string $key, int $integers, int $total, string $where, array $locations, array $columns = []): Finding
    {
        $read = $integers === $total
            ? "The {$total} `{$key}://` identifiers read are integers"
            : "{$integers} of the {$total} `{$key}://` identifiers read are integers";

        return Finding::breaking(
            "{$read}, which look like ids, and 2.0 maps `{$key}` to {$where}.",
            $this->rewriteFix($key, $columns),
            $locations,
        );
    }

    /**
     * How many distinct identifiers of a list match a model's column.
     *
     * @param  list<string>  $identifiers
     */
    protected function countFound(Model $model, string $column, array $identifiers): int
    {
        return count($identifiers) === 0 ? 0 : $model->newQueryWithoutScopes()->whereIn($column, $identifiers)->distinct()->count($column);
    }

    /**
     * How to fix the references of a key that match nothing. For `media://` by id, the
     * rewrite to uids of the mediatheque's upgrade guide: `json-data:rewrite-references`
     * for the columns cast with `JsonDataCast`, whose declarations it reads, and
     * `mediatheque:upgrade --references` for the others, which it reads as raw JSON (#231),
     * with `--reference-key=media`: without it, it rewrites `medias://<id>` too.
     *
     * @param  array<string, bool>|null  $columns  The columns that hold references by id, as `table.column`, and whether a model casts them with `JsonDataCast`; null when they aren't by id.
     */
    protected function rewriteFix(string $key, ?array $columns = null): string
    {
        if ($key !== 'media' || is_null($columns)) {
            return "Map `{$key}` to the model and column its identifiers are, or rewrite the references.";
        }

        $uncast = array_keys(array_filter($columns, fn (bool $cast) => ! $cast));
        $fixes = [];
        if (count($uncast) < count($columns) || count($columns) === 0) {
            $fixes[] = (count($uncast) > 0 ? 'In the columns cast with `JsonDataCast`, rewrite' : 'Rewrite')
                .' them to uids once the mediatheque is upgraded: `php artisan json-data:rewrite-references --from=media --from-column=id --to=media`.';
        }
        if (count($uncast) > 0) {
            $references = implode(' ', array_map(fn (string $column) => "--references={$column}", $uncast));
            $fixes[] = (count($uncast) < count($columns) ? 'In the columns no model casts with `JsonDataCast`, rewrite' : 'No model casts their columns with `JsonDataCast`: rewrite')
                ." them to uids with the mediatheque (2.0.0-alpha.19 or later): `php artisan mediatheque:upgrade {$references} --reference-key=media`. `--reference-key=media` leaves the `medias://` references as they are, which the site reads by id.";
        }

        return implode(' ', $fixes);
    }

    /**
     * Whether a model's table exists. A database that can't be read is left to the query.
     */
    protected function hasTable(Model $model): bool
    {
        try {
            return $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable());
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Whether a model's table has a column. A table that can't be read is left to the query.
     */
    protected function hasColumn(Model $model, string $column): bool
    {
        try {
            return $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $column);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Whether a class is the mediatheque's media model, which `media://` maps to by uid.
     */
    protected function isMediathequeMedia(string $class): bool
    {
        $models = 'Folklore\\Mediatheque\\Support\\Models';

        return class_exists($models) && is_a($class, $models::media(), true);
    }

    /**
     * The model and column of each key: the keys mapped with `JsonData::map()`, and the
     * keys of the medias module when it is off, as it will map them once it is on.
     *
     * @return array<string, array{class-string<Model>, string}>
     */
    protected function targets(Site $site): array
    {
        $targets = [];
        foreach (JsonData::keys() as $key => $target) {
            $targets[$key] = [$target->model, $target->column()];
        }

        $models = 'Folklore\\Mediatheque\\Support\\Models';
        if (! $site->moduleEnabled('medias') && class_exists($models)) {
            $media = $models::media();
            $targets['media'] ??= [$media, 'uid'];
            $targets['medias'] ??= [$media, (new $media)->getKeyName()];
        }

        return $targets;
    }

    /**
     * The JSON attributes of a model, with `JsonDataCast` or null for a plain cast.
     *
     * @return array<string, string|null>
     */
    public function jsonAttributes(Model $model): array
    {
        $attributes = [];
        foreach ($model->getCasts() as $attribute => $cast) {
            $class = explode(':', $cast)[0];
            if (is_a($class, JsonDataCast::class, true) || is_a($class, LegacyJsonDataCast::class, true)) {
                $attributes[$attribute] = JsonDataCast::class;
            } elseif (in_array($class, self::JSON_CASTS, true)) {
                $attributes[$attribute] = null;
            }
        }

        return $attributes;
    }

    /**
     * The strings that look like references at paths that a column cast with `JsonDataCast`
     * doesn't declare: the cast neither reads nor writes them, nor does
     * `json-data:rewrite-references`, so they can be the data's own, such as the ids of
     * another system in a document of an external format (#201).
     *
     * @param  list<string>  $paths
     */
    protected function undeclared(string $class, string $attribute, array $paths, bool $declares): Finding
    {
        $message = $declares
            ? "`{$class}::{$attribute}` holds strings that look like references at paths it doesn't declare, besides those it declares"
            : "`{$class}::{$attribute}` is cast with `JsonDataCast` but declares no reference path, and holds strings that look like references";

        return Finding::info(
            $message.': the cast neither reads nor writes them, and `json-data:rewrite-references` leaves them as they are.',
            'Nothing to do if they are the data\'s own, such as the ids of another system. If they are references to the site\'s models, declare these paths, with their keys, in `getJsonDataRelations()` or `jsonDataSchema()`, then run the check again.',
            $paths,
        );
    }

    /**
     * The references of a JSON attribute in the model's rows, read as stored: by path,
     * with a `*` for list indexes, then by key, their count and identifiers. For an
     * attribute cast with `JsonDataCast`, only those at the paths it declares for each
     * row; the strings elsewhere are `undeclared`, as `path → key:// (count)`, and
     * `declares` says whether it declares a path in any row.
     *
     * @return array{declared: array<string, array<string, array{count: int, identifiers: list<string>}>>, undeclared: list<string>, declares: bool}
     */
    protected function read(Model $model, string $attribute, bool $cast, int $limit): array
    {
        $declared = [];
        $undeclared = [];
        $declares = false;
        foreach (self::storedValues($model, $attribute, $limit) as $value) {
            $declares = $this->collectValue($model, $attribute, $cast, $value, $declared, $undeclared) || $declares;
        }
        ksort($declared);
        ksort($undeclared);

        $paths = [];
        foreach ($undeclared as $path => $keys) {
            foreach ($keys as $key => $found) {
                $paths[] = "{$attribute}.{$path} → {$key}:// ({$found['count']})";
            }
        }

        return ['declared' => $declared, 'undeclared' => $paths, 'declares' => $declares];
    }

    /**
     * Collects the references of one stored value (`collect()`), at the paths that the
     * cast declares for it when the attribute is cast with `JsonDataCast`, and returns
     * whether it declares any.
     *
     * @param  array<mixed>  $value
     * @param  array<string, array<string, array{count: int, identifiers: list<string>}>>  $declared
     * @param  array<string, array<string, array{count: int, identifiers: list<string>}>>  $undeclared
     */
    protected function collectValue(Model $model, string $attribute, bool $cast, array $value, array &$declared, array &$undeclared): bool
    {
        $declaredPaths = null;
        $declares = false;
        if ($cast) {
            $patterns = [];
            foreach (JsonData::referencePaths($model, $attribute, $value) as $entry) {
                array_push($patterns, ...$entry['patterns']);
            }
            $declares = count($patterns) > 0;
            // The concrete paths of the value that the patterns match, with their conditions
            // (a union's variant, `blocks.*.image` when `blocks.*` is of `type` `text`), as
            // laravel-json-data matches them
            $declaredPaths = array_fill_keys(array_map(strval(...), PathPattern::matching($patterns, $value)), true);
        }
        $this->collect($value, '', '', $declaredPaths, $declared, $undeclared);

        return $declares;
    }

    /**
     * The decoded values of a JSON attribute in the model's rows that are not null, in key
     * order: every row with a limit of 0, else the first `$limit` rows. Read by key, in
     * chunks of `Upgrade::CHUNK` rows, so that a large table never lands in memory at once
     * (MySQL buffers a whole cursor's result set). A value that doesn't decode to an
     * array is skipped.
     *
     * @return iterable<int, array<mixed>>
     */
    public static function storedValues(Model $model, string $attribute, int $limit): iterable
    {
        $key = $model->getKeyName();
        $query = $model->newQueryWithoutScopes()->toBase()->select([$key, $attribute])->whereNotNull($attribute);
        $chunk = $limit > 0 ? min($limit, Upgrade::CHUNK) : Upgrade::CHUNK;

        $read = 0;
        foreach ($query->lazyById($chunk, $key) as $row) {
            $raw = ((array) $row)[$attribute] ?? null;
            $value = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($value)) {
                yield $value;
            }
            if ($limit > 0 && ++$read >= $limit) {
                return;
            }
        }
    }

    /**
     * Collects the strings that look like references, by path with a `*` for list
     * indexes: into `$declared` where the concrete path is one of the declared paths (or
     * without declared paths, for a plain JSON cast), else into `$undeclared`.
     *
     * @param  array<mixed>  $value
     * @param  array<string, true>|null  $paths  The concrete declared paths, as keys.
     * @param  array<string, array<string, array{count: int, identifiers: list<string>}>>  $declared
     * @param  array<string, array<string, array{count: int, identifiers: list<string>}>>  $undeclared
     */
    protected function collect(array $value, string $prefix, string $concretePrefix, ?array $paths, array &$declared, array &$undeclared): void
    {
        foreach ($value as $segment => $item) {
            $path = $prefix.(is_int($segment) ? '*' : $segment);
            $concrete = $concretePrefix.$segment;
            if (is_array($item)) {
                $this->collect($item, $path.'.', $concrete.'.', $paths, $declared, $undeclared);
            } elseif (is_string($item) && preg_match('#^('.JsonData::KEY_PATTERN.')://(\S+)$#', $item, $match) === 1) {
                if (in_array(strtolower($match[1]), JsonCodeCheck::URL_SCHEMES, true)) {
                    continue;
                }
                if (is_null($paths) || isset($paths[$concrete])) {
                    self::count($declared, $path, $match[1], $match[2]);
                } else {
                    self::count($undeclared, $path, $match[1], $match[2]);
                }
            }
        }
    }

    /**
     * @param  array<string, array<string, array{count: int, identifiers: list<string>}>>  $references
     */
    private static function count(array &$references, string $path, string $key, string $identifier): void
    {
        $found = $references[$path][$key] ?? ['count' => 0, 'identifiers' => []];
        $found['count']++;
        if (count($found['identifiers']) < self::SAMPLE && ! in_array($identifier, $found['identifiers'], true)) {
            $found['identifiers'][] = $identifier;
        }
        $references[$path][$key] = $found;
    }
}
