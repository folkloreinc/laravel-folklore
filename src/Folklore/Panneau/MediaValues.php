<?php

namespace Folklore\Panneau;

use Folklore\Contracts\Entities\HasModel;
use Folklore\Entities\Image;
use Folklore\Panneau\Fields\Blocks;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Media;
use Panneau\Fields\Repeater;
use Panneau\Media\MediaTransform;
use Panneau\Resources\MediaResource;
use Panneau\Resources\ResourceRegistry;

/**
 * Turns the media that an item's values hold with the edits they keep for this use into the
 * values Panneau reads (`{ "id", "resource", "transform" }`), so that the image editor shows the
 * crop and the focal point that were saved: Panneau serializes a media item without a transform.
 *
 * A media with a transform is an `Image` entity with one (`Image::fromValue()`), or the value of
 * the cast of a field declared with `Json::media(transform: true)`: `{ "id": <media>, "transform" }`.
 * Other entities become their model, which Panneau references; a media that is gone
 * (`{ "id": null }`) is null; anything else is left as it is. A field that keeps no transforms
 * (`transforms(false)`, or `panneau.media.transforms` set to false) gets none.
 *
 * @internal Used by `Blocks` and `Resources\Concerns\ReadsMediaValues`.
 */
final class MediaValues
{
    /**
     * Maps the values of the media fields among fields, and of the groups and repeaters among
     * them, at any depth (#191). A `Blocks` field resolves its own media.
     *
     * @template TKey of array-key
     *
     * @param  iterable<Field>  $fields
     * @param  array<TKey, mixed>  $values
     * @return array<TKey, mixed>
     */
    public static function map(iterable $fields, array $values): array
    {
        foreach ($fields as $field) {
            $name = $field->name();
            if ($field instanceof Blocks || ! isset($values[$name])) {
                continue;
            }
            $value = $values[$name];
            if ($field instanceof Media) {
                $values[$name] = self::value($field, $value);
            } elseif ($field instanceof Group && is_array($value)) {
                $values[$name] = self::map($field->getFields(), $value);
            } elseif ($field instanceof Repeater && is_array($value) && array_is_list($value)) {
                foreach ($field->levels($value) as $level) {
                    if ($level->index !== null && is_array($level->values)) {
                        $value[$level->index] = self::map($level->fields, $level->values);
                    }
                }
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /**
     * The value of a media field: each locale of a localized one, each media of a multiple one.
     */
    public static function value(Media $field, mixed $value): mixed
    {
        $libraries = null;
        $convert = function (mixed $entry) use ($field, &$libraries): mixed {
            return self::entry($entry, $field->keepsTransforms(), function () use ($field, &$libraries): array {
                return $libraries ??= self::libraries($field->libraries());
            });
        };
        $values = fn (mixed $value): mixed => $field->isMultiple() && is_array($value) && array_is_list($value)
            ? array_map($convert, $value)
            : $convert($value);

        return self::isLocalized($field, $value) && is_array($value)
            ? array_map($values, $value)
            : $values($value);
    }

    /**
     * One media, of any of the libraries, without a field.
     */
    public static function media(mixed $value): mixed
    {
        return self::entry($value, config('panneau.media.transforms', true) !== false, fn (): array => self::libraries([]));
    }

    /**
     * @param  \Closure(): array<string, MediaResource>  $libraries
     */
    private static function entry(mixed $entry, bool $keepsTransforms, \Closure $libraries): mixed
    {
        $transform = null;
        $isReference = false;
        if ($entry instanceof Image) {
            $transform = $entry->transform();
            $item = $entry->getModel();
        } elseif ($entry instanceof HasModel) {
            return $entry->getModel();
        } elseif (is_array($entry) && array_key_exists('id', $entry) && (is_object($entry['id']) || $entry['id'] === null)) {
            if ($entry['id'] === null) {
                return null;
            }
            $isReference = true;
            $transform = $entry['transform'] ?? null;
            $item = $entry['id'] instanceof HasModel ? $entry['id']->getModel() : $entry['id'];
        } else {
            return $entry;
        }
        $transform = $keepsTransforms ? MediaTransform::normalize($transform) : null;
        if ($transform === null && ! $isReference) {
            return $item;
        }

        $library = self::libraryOfItem($libraries(), $item);
        $value = $library !== null
            ? ['id' => app(ResourceRegistry::class)->repository($library)->id($item), 'resource' => $library->id()]
            : ['id' => Media::idOf(data_get($item, 'id'))];
        if ($transform !== null) {
            $value['transform'] = $transform;
        }

        return $value;
    }

    /**
     * The libraries of a media field, by id: those it names, or every library.
     *
     * @param  list<string>  $names
     * @return array<string, MediaResource>
     */
    private static function libraries(array $names): array
    {
        $libraries = [];
        foreach (app(ResourceRegistry::class)->mediaLibraries($names) as $library) {
            $libraries[$library->id()] = $library;
        }

        return $libraries;
    }

    /**
     * Whether the value of a media field is keyed by locale.
     */
    private static function isLocalized(Media $field, mixed $value): bool
    {
        return $field->isLocalized() && is_array($value) && ! array_is_list($value) && ! array_key_exists('id', $value);
    }

    /**
     * The library of a media item, such as a model that the cast resolved: the first of the
     * libraries whose items are of its class, or the only one.
     *
     * @param  array<string, MediaResource>  $libraries
     */
    private static function libraryOfItem(array $libraries, object $item): ?MediaResource
    {
        foreach ($libraries as $library) {
            $class = $library->itemClass();
            if ($class !== null && $item instanceof $class) {
                return $library;
            }
        }

        return count($libraries) === 1 ? reset($libraries) : null;
    }
}
