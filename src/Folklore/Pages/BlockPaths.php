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
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Where the blocks of a model are, in its JSON attributes (docs/decisions/0026): the lists of
 * blocks of its `jsonDataSchema()` (`Json::blocks()`), at paths such as `sections.*.blocks`,
 * with a `*` for each item of a list or a map.
 *
 * A list of blocks in a variant of a union is kept to the objects of that variant: the
 * union's segment carries a condition on its discriminator, `hero[type=video].blocks`, or
 * `[type=video].blocks` for a union at the root of the attribute. Two variants may then hold
 * different lists, or a list and other items, under the same key. The condition is this
 * class's own notation, read by `map()`; a variant's value must not hold `.`, `[` or `]`.
 */
final class BlockPaths
{
    /**
     * The lists of blocks of a model, by JSON attribute and path within it. A schema that
     * can't be read throws: the blocks of the model would be left out.
     *
     * @return array<string, array<string, BlocksType>>
     *
     * @throws InvalidBlockSchema
     */
    public static function of(Model $model): array
    {
        $paths = [];
        foreach ($model->getCasts() as $attribute => $cast) {
            $class = explode(':', $cast)[0];
            if (! is_a($class, JsonDataCast::class, true)) {
                continue;
            }
            try {
                $schema = JsonData::schema($model, (string) $attribute);
            } catch (Throwable $e) {
                throw InvalidBlockSchema::of($model, (string) $attribute, $e);
            }
            $found = is_null($schema) ? [] : self::in($schema);
            if (count($found) > 0) {
                $paths[(string) $attribute] = $found;
            }
        }

        return $paths;
    }

    /**
     * The lists of blocks under a node of a schema, by path, with a `*` for each item of a
     * list or a map, and a condition for each union they are in (`hero[type=video].blocks`). A list of blocks is not walked into: the blocks of its blocks are its own.
     *
     * @return array<string, BlocksType>
     *
     * @internal
     */
    public static function in(Type $node): array
    {
        $paths = [];
        self::walk($node, [], $paths);

        return $paths;
    }

    /**
     * Maps each list found at a path of the data, with a `*` for each item of a list, and a
     * condition on the discriminator of a union (`[type=video]`): the callback gets the list
     * and its concrete path, and gives the new list. A value of another variant is left.
     *
     * @param  array<array-key, mixed>  $data
     * @param  Closure(array<array-key, mixed>, string): array<array-key, mixed>  $callback
     * @return array<array-key, mixed>
     */
    public static function map(array $data, string $path, Closure $callback, string $prefix = ''): array
    {
        $segments = self::segments($path);
        [$segment, $condition] = self::condition((string) array_shift($segments));
        $rest = implode('.', $segments);
        // A condition on the value itself: a union at the root of the attribute
        if ($segment === '') {
            if (! is_null($condition) && ! self::matches($data, $condition)) {
                return $data;
            }

            return $rest === '' ? $callback($data, $prefix) : self::map($data, $rest, $callback, $prefix);
        }
        $keys = $segment === '*' ? array_keys($data) : [$segment];
        foreach ($keys as $key) {
            if (! array_key_exists($key, $data) || ! is_array($data[$key])) {
                continue;
            }
            if (! is_null($condition) && ! self::matches($data[$key], $condition)) {
                continue;
            }
            $concrete = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $data[$key] = $rest === '' ? $callback($data[$key], $concrete) : self::map($data[$key], $rest, $callback, $concrete);
        }

        return $data;
    }

    /**
     * The segments of a path: split on the dots that are not in a condition.
     *
     * @return list<string>
     */
    private static function segments(string $path): array
    {
        $segments = preg_split('/\.(?![^\[\]]*\])/', $path);

        return $segments === false ? [$path] : $segments;
    }

    /**
     * A segment and its condition on a union's discriminator, if it has one.
     *
     * @return array{0: string, 1: array{0: string, 1: string}|null}
     */
    private static function condition(string $segment): array
    {
        if (preg_match('/^(.*)\[([^\[\]=]+)=([^\[\]]*)\]$/', $segment, $matches) === 1) {
            return [$matches[1], [$matches[2], $matches[3]]];
        }

        return [$segment, null];
    }

    /**
     * Whether a value is an object of the variant of a condition, as `UnionType::getVariant()`
     * reads its discriminator.
     *
     * @param  array<array-key, mixed>  $value
     * @param  array{0: string, 1: string}  $condition
     */
    private static function matches(array $value, array $condition): bool
    {
        [$discriminator, $variant] = $condition;
        $type = $value[$discriminator] ?? null;

        return (is_string($type) || is_int($type)) && (string) $type === $variant;
    }

    /**
     * @param  list<string>  $segments
     * @param  array<string, BlocksType>  $paths
     */
    private static function walk(Type $node, array $segments, array &$paths): void
    {
        if ($node instanceof BlocksType) {
            $paths[implode('.', $segments)] = $node;

            return;
        }
        if ($node instanceof ObjectType) {
            foreach ($node->getProperties() as $name => $property) {
                self::walk($property, [...$segments, (string) $name], $paths);
            }
        } elseif ($node instanceof ListType || $node instanceof MapType) {
            self::walk($node->getOf(), [...$segments, '*'], $paths);
        } elseif ($node instanceof UnionType) {
            // Each variant's lists apply to the objects of that variant only
            $last = count($segments) > 0 ? (string) array_pop($segments) : '';
            foreach ($node->getVariants() as $value => $variant) {
                self::walk($variant, [...$segments, $last.'['.$node->getDiscriminator().'='.$value.']'], $paths);
            }
        }
    }
}
