<?php

namespace Folklore\Upgrade\Checks;

use Folklore\ServiceProvider;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\ModuleUsage;
use Folklore\Upgrade\Site;

/**
 * The packages that 1.1 required and 2.0 only suggests: a site that uses them requires
 * them itself, or Composer removes them when it updates.
 *
 * @internal
 */
final class PackagesCheck implements Check
{
    /**
     * The packages that features outside the module checks need: [class or namespace,
     * package, what].
     *
     * @var list<array{string, string, string}>
     */
    public const FEATURES = [
        ['Folklore\\Composers\\', 'folklore/laravel-locale', 'the view composers, which read `locale.locales`'],
        ['Folklore\\Services\\Google\\Places', 'google/apiclient', 'Google Places'],
        ['Folklore\\Services\\Google\\Drive', 'parsecsv/php-parsecsv', 'the CSV export of Google Drive'],
        ['Folklore\\Contracts\\Services\\Google\\Drive', 'parsecsv/php-parsecsv', 'the CSV export of Google Drive'],
        ['Folklore\\Services\\CustomerIo\\', 'guzzlehttp/guzzle', 'the Customer.io client'],
        ['Folklore\\Services\\Google\\', 'guzzlehttp/guzzle', 'the Google services'],
    ];

    /**
     * The lines that call a feature without naming its class: [pattern, package, what].
     *
     * @var list<array{string, string, string}>
     */
    public const CALLS = [
        ['/->loadCsvFromSheetUrl\s*\(/', 'parsecsv/php-parsecsv', 'the CSV export of Google Drive'],
    ];

    /**
     * The versions of the packages that 2.0 suggests one of.
     *
     * @var array<string, string>
     */
    public const VERSIONS = [
        'parsecsv/php-parsecsv' => '^1.3',
    ];

    public function title(): string
    {
        return 'Packages';
    }

    public function check(Site $site): iterable
    {
        if (! $site->hasComposerFile()) {
            yield Finding::info('No composer.json was found at the base path: the packages the site requires were not checked.');

            return;
        }

        $required = $site->requiredPackages();
        $needed = [];
        $locations = [];
        $used = ModuleUsage::of($site);
        foreach (ServiceProvider::MODULES as $module => $requirements) {
            if (! $site->moduleEnabled($module) && ! isset($used[$module])) {
                continue;
            }
            foreach ($requirements as $package) {
                [$name] = explode(' ', $package);
                $needed[$name][] = "the `{$module}` module";
            }
        }
        foreach (self::FEATURES as [$class, $package, $what]) {
            foreach ($site->references($class) as $occurrence) {
                $needed[$package][] = $what;
                $locations[$package][] = $occurrence->location();
            }
        }
        foreach (self::CALLS as [$pattern, $package, $what]) {
            foreach ($site->matches($pattern) as $occurrence) {
                $needed[$package][] = $what;
                $locations[$package][] = $occurrence->location();
            }
        }

        foreach ($needed as $package => $reasons) {
            if (! in_array($package, $required, true)) {
                $reasons = array_values(array_unique($reasons));
                yield Finding::todo(
                    "The site doesn't require `{$package}`, which 1.1 required and 2.0 only suggests. It needs it for ".implode('; ', $reasons).'.',
                    'composer require '.$package.(isset(self::VERSIONS[$package]) ? ':'.self::VERSIONS[$package] : ''),
                    array_values(array_unique($locations[$package] ?? [])),
                );
            }
        }
    }
}
