<?php

namespace Folklore\Tests\Feature\Panneau\Fixtures\MediaValues;

use Folklore\Contracts\Entities\HasModel;
use Folklore\Contracts\Entities\Page as PageContract;
use Folklore\Contracts\Repositories\Pages;
use Folklore\Entities\Image as ImageEntity;
use Panneau\Fields\Group;
use Panneau\Fields\Image;
use Panneau\Fields\Text;
use Panneau\Resources\Resource;

/**
 * A resource with its own `toItem()`, which gives the values of the cast as they are
 * (`{ "id": <media>, "transform" }`), and `Image` entities, with no conversion: the plugin's
 * `MediaValueReader` reads them.
 */
class RawImagePages extends Resource
{
    public function id(): string
    {
        return 'raw-image-pages';
    }

    public function repository(): string
    {
        return Pages::class;
    }

    public function itemClass(): string
    {
        return PageContract::class;
    }

    public function fields(): array
    {
        return [
            Text::make('title')->localized(),
            Image::make('image'),
            Image::make('poster')->localized(),
            Image::make('gallery')->multiple(),
            Group::make('share')->fields([Image::make('image')]),
            Image::make('fixed')->transforms(false),
            Image::make('entity'),
            Image::make('entities')->multiple(),
        ];
    }

    public function toItem(object $item, ?array $names = null): array
    {
        $data = $item instanceof HasModel ? $item->getModel()->getAttribute('data') : null;

        return [
            'title' => data_get($data, 'title'),
            'image' => data_get($data, 'image'),
            'poster' => data_get($data, 'poster'),
            'gallery' => data_get($data, 'gallery'),
            'share' => ['image' => data_get($data, 'image')],
            'fixed' => data_get($data, 'image'),
            'entity' => ImageEntity::fromValue(data_get($data, 'image')),
            'entities' => array_map(
                fn (mixed $value): mixed => ImageEntity::fromValue($value),
                (array) data_get($data, 'gallery'),
            ),
        ];
    }
}
