<?php

namespace Folklore\Tests\Feature\Panneau\Fixtures\MediaValues;

use Folklore\Contracts\Entities\HasModel;
use Folklore\Contracts\Entities\Page as PageContract;
use Folklore\Contracts\Repositories\Pages;
use Folklore\Panneau\Resources\Concerns\ReadsMediaValues;
use Panneau\Fields\Group;
use Panneau\Fields\Image;
use Panneau\Fields\Text;
use Panneau\Resources\Resource;

/**
 * A resource with its own `toItem()`, which gives the values of the cast as they are
 * (`{ "id": <media>, "transform" }`) and passes them through `withMediaValues()`.
 */
class RawImagePages extends Resource
{
    use ReadsMediaValues;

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
        ];
    }

    public function toItem(object $item, ?array $names = null): array
    {
        $data = $item instanceof HasModel ? $item->getModel()->getAttribute('data') : null;

        return $this->withMediaValues($item, [
            'title' => data_get($data, 'title'),
            'image' => data_get($data, 'image'),
            'poster' => data_get($data, 'poster'),
            'gallery' => data_get($data, 'gallery'),
            'share' => ['image' => data_get($data, 'image')],
            'fixed' => data_get($data, 'image'),
        ]);
    }

    /**
     * One value, through `mediaValue()`, for the tests.
     */
    public static function convert(mixed $value): mixed
    {
        return static::mediaValue($value);
    }
}
