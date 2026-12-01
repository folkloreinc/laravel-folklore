<?php

namespace Folklore\Panneau;

use Illuminate\Container\Container;
use Panneau\Panels\Panels;

/**
 * The locales of the admin's localized fields, those its forms show: the current panel's
 * `locales` (`Panels::config()`), which a panel other than the default one may replace, or
 * `panneau.locales` with a laravel-panneau that has no panels. The app's locale when there
 * are none, as Panneau's definition does.
 */
final class AdminLocales
{
    /**
     * @return list<string>
     */
    public static function current(): array
    {
        $container = Container::getInstance();
        $locales = class_exists(Panels::class) && $container->bound(Panels::class)
            ? $container->make(Panels::class)->config('locales')
            : $container->make('config')->get('panneau.locales');
        $locales = is_array($locales) ? array_values(array_filter($locales, fn (mixed $locale): bool => is_string($locale) && $locale !== '')) : [];

        return count($locales) > 0 ? $locales : [(string) $container->make('app')->getLocale()];
    }
}
