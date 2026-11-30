<?php

namespace Folklore\Pages;

use Closure;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\ListType;
use Folklore\JsonData\Schema\MapType;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\JsonData\Schema\Type;
use Folklore\JsonData\Schema\UnionType;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Where the blocks of a model are, in its JSON attributes (docs/decisions/0026): the lists of
 * blocks of its `jsonDataSchema()` (`Json::blocks()`), and the paths that `site.blocks.models`
 * declares for it, such as `data.sections.*.blocks`, with a `*` for each item of a list.
 */
final class BlockPaths
{
    /**
     * The paths of the blocks of a model, by JSON attribute, with the set of each.
     *
     * @return array<string, array<string, string>> The set of each path, by path within the attribute.
     */
    public static function of(Model $model, ?Repository $config = null): array
    {
        $paths = [];
        foreach ($model->getCasts() as $attribute => $cast) {
            $class = explode(':', $cast)[0];
            if (! is_a($class, JsonDataCast::class, true)) {
                continue;
            }
            try {
                $schema = JsonData::schema($model, (string) $attribute);
            } catch (Throwable) {
                $schema = null;
            }
            if (! is_null($schema)) {
                self::walk($schema, [], $paths[(string) $attribute]);
            }
        }

        foreach (self::declared($model, $config) as $attribute => $declared) {
            $paths[$attribute] = [...$paths[$attribute] ?? [], ...$declared];
        }

        return array_filter($paths, fn (?array $found) => is_array($found) && count($found) > 0);
    }

    /**
     * The paths that `site.blocks.models` declares for a model's class or one of its parents:
     * a list of paths (`data.blocks`), or the set of each path
     * (`'data.blocks' => 'articles'`), the pages' set by default.
     *
     * @return array<string, array<string, string>>
     */
    public static function declared(Model|string $model, ?Repository $config = null): array
    {
        $config ??= config();
        $paths = [];
        foreach ((array) $config->get('site.blocks.models', []) as $class => $declared) {
            if (! is_string($class) || ! is_a($model, $class, true)) {
                continue;
            }
            foreach ((array) $declared as $path => $set) {
                if (is_int($path)) {
                    [$path, $set] = [$set, BlockRegistry::PAGES];
                }
                if (! is_string($path) || ! str_contains($path, '.') || ! is_string($set)) {
                    continue;
                }
                [$attribute, $path] = explode('.', $path, 2);
                $paths[$attribute][$path] = $set;
            }
        }

        return $paths;
    }

    /**
     * Maps each list found at a path of the data, with a `*` for each item of a list: the
     * callback gets the list and its concrete path, and gives the new list.
     *
     * @param  array<array-key, mixed>  $data
     * @param  Closure(array<array-key, mixed>, string): array<array-key, mixed>  $callback
     * @return array<array-key, mixed>
     */
    public static function map(array $data, string $path, Closure $callback, string $prefix = ''): array
    {
        $segments = explode('.', $path);
        $segment = array_shift($segments);
        $rest = implode('.', $segments);
        $keys = $segment === '*' ? array_keys($data) : [$segment];
        foreach ($keys as $key) {
            if (! array_key_exists($key, $data) || ! is_array($data[$key])) {
                continue;
            }
            $concrete = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $data[$key] = $rest === '' ? $callback($data[$key], $concrete) : self::map($data[$key], $rest, $callback, $concrete);
        }

        return $data;
    }

    /**
     * @param  list<string>  $segments
     * @param  array<string, string>|null  $paths
     */
    private static function walk(Type $node, array $segments, ?array &$paths): void
    {
        if ($node instanceof BlocksType) {
            $paths[implode('.', $segments)] = $node->set;

            return;
        }
        if ($node instanceof ObjectType) {
            foreach ($node->getProperties() as $name => $property) {
                self::walk($property, [...$segments, (string) $name], $paths);
            }
        } elseif ($node instanceof ListType || $node instanceof MapType) {
            self::walk($node->getOf(), [...$segments, '*'], $paths);
        } elseif ($node instanceof UnionType) {
            foreach ($node->getVariants() as $variant) {
                self::walk($variant, $segments, $paths);
            }
        }
    }
}
