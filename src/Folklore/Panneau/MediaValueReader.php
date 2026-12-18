<?php

namespace Folklore\Panneau;

use ArrayObject;
use Folklore\Contracts\Entities\HasModel;
use Folklore\Entities\Image;
use Panneau\Contracts\MediaValueReader as MediaValueReaderContract;
use Panneau\Media\MediaTransform;
use Panneau\Media\MediaValue;

/**
 * Reads Folklore's entities in the values of Panneau's `media` and `image` fields, so that a
 * resource's `toItem()` or a field's `resolveUsing()` can give them as they are, and the image
 * editor shows the edits saved for this use (its crop, its focal point):
 *
 * - an `Image` entity is its model, with its transform (`Image::fromValue()`, `withTransform()`);
 * - another entity with a model (`HasModel`) is its model;
 * - the value of the cast of `Json::media(transform: true)`, `{ "id": <model|entity>, "transform" }`,
 *   is the model, with the transform.
 *
 * Anything else is read by the reader it decorates, Panneau's default. The transform is
 * normalized (`MediaTransform::normalize()`, null when it is invalid), and the field drops it
 * when it keeps none (`transforms(false)`, or `panneau.media.transforms` set to false,
 * as in the legacy mode of image URLs).
 *
 * @internal Registered by `PanneauServiceProvider`.
 */
final class MediaValueReader implements MediaValueReaderContract
{
    public function __construct(private readonly MediaValueReaderContract $reader) {}

    public function read(mixed $value): ?MediaValue
    {
        if ($value instanceof Image) {
            return new MediaValue($value->getModel(), MediaTransform::normalize($value->transform()));
        }
        if ($value instanceof HasModel) {
            return new MediaValue($value->getModel());
        }
        $entry = $value instanceof ArrayObject ? $value->getArrayCopy() : $value;
        if (is_array($entry) && ($entry['id'] ?? null) instanceof HasModel) {
            $media = $entry['id'];
            $transform = $entry['transform'] ?? ($media instanceof Image ? $media->transform() : null);
            $resource = $entry['resource'] ?? null;

            return new MediaValue(
                $media->getModel(),
                MediaTransform::normalize($transform),
                is_string($resource) && $resource !== '' ? $resource : null,
            );
        }

        // A model, `{ "id": <model>, "transform" }`, an id or a stored reference
        return $this->reader->read($value);
    }
}
