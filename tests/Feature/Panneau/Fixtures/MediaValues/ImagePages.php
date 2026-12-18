<?php

namespace Folklore\Tests\Feature\Panneau\Fixtures\MediaValues;

use Folklore\Contracts\Entities\HasModel;
use Folklore\Entities\Image as ImageEntity;
use Folklore\Panneau\Resources\Pages;
use Panneau\Fields\Image;

/**
 * The pages resource of a site that adds image fields, read as `Image` entities with their
 * transform (`Image::fromValue()`): the plugin's `MediaValueReader` gives the transform back to
 * the editor.
 */
class ImagePages extends Pages
{
    public function id(): string
    {
        return 'image-pages';
    }

    public function fields(): array
    {
        return static::insertAfter(
            parent::fields(),
            'description',
            Image::make('image')->resolveUsing(fn (object $page): mixed => ImageEntity::fromValue(self::dataOf($page, 'image'))),
            Image::make('poster')->localized()->resolveUsing(static::localized(
                fn (object $page, string $locale): mixed => ImageEntity::fromValue(self::dataOf($page, 'poster.'.$locale)),
            )),
            Image::make('gallery')->multiple()->resolveUsing(fn (object $page): array => array_map(
                fn (mixed $value): mixed => ImageEntity::fromValue($value),
                (array) self::dataOf($page, 'gallery'),
            )),
        );
    }

    /**
     * A value of the page's data, as the cast resolves it.
     */
    private static function dataOf(object $page, string $path): mixed
    {
        return $page instanceof HasModel ? data_get($page->getModel()->getAttribute('data'), $path) : null;
    }
}
