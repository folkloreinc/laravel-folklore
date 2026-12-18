<?php

namespace Folklore\Panneau\Resources\Concerns;

use Folklore\Panneau\MediaValues;
use Panneau\Fields\Media;

/**
 * Gives the image editor of the admin the edits that an image keeps for this use (its crop,
 * its focal point), for the image fields of a resource: Panneau serializes a media item
 * without a transform, so the editor would show none, and saving the item again would drop it.
 *
 * The values of the item's `media` and `image` fields, and of the groups and repeaters that hold
 * them, become `{ "id", "resource", "transform" }` when they hold an image with a transform: an
 * `Image` entity with one (`Image::fromValue()`), or the value of the cast of a field declared
 * with `Json::media(transform: true)` (`{ "id": <media>, "transform" }`). Other entities become
 * their model, which Panneau references. A field that keeps no transforms (`transforms(false)`,
 * or `panneau.media.transforms` set to false, as in the legacy mode of image URLs) gets none.
 *
 * A resource with its own `toItem()` passes its values through `withMediaValues()`:
 *
 * ```php
 * use ReadsMediaValues;
 *
 * public function toItem(object $item, ?array $names = null): array
 * {
 *     return $this->withMediaValues($item, [
 *         'title' => $item->title(),
 *         'image' => $item->image(), // An Image entity, with its transform
 *     ]);
 * }
 * ```
 *
 * A resource without one reads its fields' values with `resolveUsing()`: a closure that returns
 * the `Image` entity keeps its transform, which `withMediaValues()` reads after Panneau's
 * `toItem()` (the plugin's `Pages` does it). `mediaValue()` converts one value, such as the raw
 * value of the cast, which Panneau would otherwise read as no media.
 *
 * @phpstan-require-extends \Panneau\Resources\Resource
 */
trait ReadsMediaValues
{
    /**
     * The values of an item, with the media of its media fields as Panneau's image editor reads
     * them, at every level.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $values
     * @return array<TKey, mixed>
     */
    protected function withMediaValues(object $item, array $values): array
    {
        return MediaValues::map($this->itemFields($item), $values);
    }

    /**
     * One media as Panneau's image editor reads it: `{ "id", "resource", "transform" }` for an
     * image with a transform, the model for an entity without one, null for a media that is gone
     * (`{ "id": null }`), or the value as it is. Without a field, its library is the library of
     * the media's class, or the only one.
     *
     * @param  mixed  $value  An `Image` entity, a media model or entity, or the value of the cast
     *                        of `Json::media(transform: true)`: `{ "id": <media>, "transform" }`. For
     *                        a field, a list for a multiple one, keyed by locale for a localized
     *                        one.
     */
    protected static function mediaValue(mixed $value, ?Media $field = null): mixed
    {
        return $field !== null ? MediaValues::value($field, $value) : MediaValues::media($value);
    }
}
