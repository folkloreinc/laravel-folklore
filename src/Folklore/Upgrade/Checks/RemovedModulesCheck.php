<?php

namespace Folklore\Upgrade\Checks;

use Folklore\Upgrade\Finding;
use Folklore\Upgrade\Occurrence;
use Folklore\Upgrade\Site;

/**
 * What 2.0 removes, which no active site used when it was decided (decisions/0012): the
 * site manager, organisations, PubSubHubbub, the `Contactable` and Google Places'
 * `LocationType` contracts, which nothing implements or reads, and Panneau 1.x's fields and
 * resources. The `Contact` and `Person` contracts are kept: the `customerio` module reads a
 * customer's email and phone through `Contact`. The classes of 2.0's Panneau plugin, in the
 * same namespace as 1.x's, aren't removed: those named as 1.x's fields and resources are
 * Panneau 5's, which the 1.x admin can't use. Their `PageSlug::setRoutesResolver()`, which
 * the 1.x admin calls at boot, is kept while laravel-panneau 1.x is installed, so that the
 * site boots.
 *
 * @internal
 */
final class RemovedModulesCheck implements Check
{
    /**
     * The modules of `config/site.php` that 2.0 removes.
     *
     * @var list<string>
     */
    public const MODULES = ['organisations', 'sites', 'pubsubhubbub'];

    /**
     * What is removed, with its classes or namespaces (ending with a backslash).
     *
     * @var array<string, list<string>>
     */
    public const REMOVED = [
        'The site manager' => [
            'Folklore\\Site\\',
            'Folklore\\Contracts\\Site\\',
        ],
        'Organisations' => [
            'Folklore\\Repositories\\Organisations',
            'Folklore\\Contracts\\Repositories\\Organisations',
            'Folklore\\Models\\Organisation',
            'Folklore\\Models\\OrganisationInvitation',
            'Folklore\\Models\\OrganisationMember',
            'Folklore\\Entities\\Organisation',
            'Folklore\\Entities\\OrganisationInvitation',
            'Folklore\\Entities\\OrganisationMember',
            'Folklore\\Contracts\\Entities\\Organisation',
            'Folklore\\Contracts\\Entities\\OrganisationInvitation',
            'Folklore\\Contracts\\Entities\\OrganisationMember',
        ],
        'PubSubHubbub' => [
            'Folklore\\Services\\PubSubHubbub\\',
            'Folklore\\Contracts\\Services\\PubSubHubbub\\',
            'Folklore\\Console\\PubSubHubbubSubscribe',
            'Folklore\\Console\\PubSubHubbubUnsubscribe',
        ],
        'The `Contactable` and `LocationType` contracts' => [
            'Folklore\\Contracts\\Entities\\Contactable',
            'Folklore\\Contracts\\Services\\Google\\Places\\LocationType',
        ],
        'Panneau 1.x\'s fields and resources' => [
            'Folklore\\Panneau\\',
        ],
    ];

    /**
     * The classes of 2.0's Panneau plugin, which `Folklore\Panneau\` doesn't remove: every
     * class of `src/Folklore/Panneau`.
     *
     * @var list<string>
     */
    public const PANNEAU_PLUGIN = [
        'Folklore\\Panneau\\AdminLocales',
        'Folklore\\Panneau\\BlockTypes',
        'Folklore\\Panneau\\EntitiesRepository',
        'Folklore\\Panneau\\PanneauServiceProvider',
        'Folklore\\Panneau\\SearchableEntitiesRepository',
        'Folklore\\Panneau\\Auth\\AdminUsersRepository',
        'Folklore\\Panneau\\Auth\\AuthDefaults',
        'Folklore\\Panneau\\Auth\\Concerns\\ValidatesUsers',
        'Folklore\\Panneau\\Auth\\CreateNewUser',
        'Folklore\\Panneau\\Auth\\ResetUserPassword',
        'Folklore\\Panneau\\Auth\\UpdateUserPassword',
        'Folklore\\Panneau\\Auth\\UpdateUserProfileInformation',
        'Folklore\\Panneau\\Auth\\UserStore',
        'Folklore\\Panneau\\Fields\\Blocks',
        'Folklore\\Panneau\\Fields\\LegacyPageSlug',
        'Folklore\\Panneau\\Fields\\Page',
        'Folklore\\Panneau\\Fields\\Pages',
        'Folklore\\Panneau\\Fields\\PageSlug',
        'Folklore\\Panneau\\Fields\\Role',
        'Folklore\\Panneau\\MediaValues',
        'Folklore\\Panneau\\Policies\\MediaPolicy',
        'Folklore\\Panneau\\Policies\\PagePolicy',
        'Folklore\\Panneau\\Policies\\UserPolicy',
        'Folklore\\Panneau\\Resources\\Medias',
        'Folklore\\Panneau\\Resources\\Pages',
        'Folklore\\Panneau\\Resources\\Users',
        'Folklore\\Panneau\\Resources\\Concerns\\EditsFields',
        'Folklore\\Panneau\\Resources\\Concerns\\ReadsMediaValues',
        'Folklore\\Panneau\\Roles\\DefaultRoles',
        'Folklore\\Panneau\\Roles\\UserRoleStore',
    ];

    /**
     * Panneau 1.x's fields whose names 2.0 gives to Panneau 5 fields.
     *
     * @var list<string>
     */
    public const PANNEAU_1X_FIELDS = [
        'Folklore\\Panneau\\Fields\\Blocks',
        'Folklore\\Panneau\\Fields\\Page',
        'Folklore\\Panneau\\Fields\\PageSlug',
    ];

    /**
     * Panneau 1.x's resources whose names 2.0 gives to Panneau 5 resources.
     *
     * @var list<string>
     */
    public const PANNEAU_1X_RESOURCES = [
        'Folklore\\Panneau\\Resources\\Medias',
    ];

    /**
     * @param  bool|null  $hasPanneau5  Whether Panneau 5 is installed; null: it is looked up.
     */
    public function __construct(private readonly ?bool $hasPanneau5 = null) {}

    public function title(): string
    {
        return 'Removed modules';
    }

    public function check(Site $site): iterable
    {
        foreach (self::REMOVED as $what => $classes) {
            $locations = [];
            foreach ($classes as $class) {
                foreach ($site->references($class) as $occurrence) {
                    if ($class === 'Folklore\\Panneau\\' && $this->onlyNamesThePlugin($occurrence)) {
                        continue;
                    }
                    $locations[] = $occurrence->location().' ('.rtrim($class, '\\').')';
                }
            }
            if (count($locations) > 0) {
                yield Finding::breaking(
                    "{$what}: removed in 2.0.",
                    match ($what) {
                        'Panneau 1.x\'s fields and resources' => 'Move the admin to Panneau 5 and the plugin of 2.0.',
                        'The `Contactable` and `LocationType` contracts' => 'Nothing in the package reads them: remove them from the site\'s classes, or declare the interface in the application.',
                        default => 'Move the code into the application, or keep the site on 1.1.',
                    },
                    $locations,
                );
            }
        }

        if (! $this->hasPanneau5()) {
            $locations = [];
            foreach ([...self::PANNEAU_1X_FIELDS, ...self::PANNEAU_1X_RESOURCES] as $class) {
                foreach ($site->references($class) as $occurrence) {
                    $locations[] = $occurrence->location().' ('.$class.')';
                }
            }
            if (count($locations) > 0) {
                yield Finding::breaking(
                    'Panneau 1.x\'s `Blocks`, `Page` and `PageSlug` fields and `Medias` resource: in 2.0, these classes are Panneau 5\'s, with another API.',
                    'Move the admin to Panneau 5 and the plugin of 2.0 (docs/upgrade.md, "Panneau 5").',
                    $locations,
                );
            }
        }

        $resolvers = array_map(fn (Occurrence $occurrence) => $occurrence->location(), $site->matches('/::setRoutesResolver\s*\(/'));
        if (count($resolvers) > 0) {
            yield Finding::todo(
                '`PageSlug::setRoutesResolver()`: 1.x\'s routes of the page slug field. While laravel-panneau 1.x is installed, 2.0 keeps the method so that the site boots, but it does nothing; Panneau 5\'s `PageSlug` doesn\'t have it.',
                'Remove the call when the admin moves to Panneau 5: its `PageSlug` builds the URL from `site.pages.routes`; check that they match the site\'s routes, or set `url()` on the field.',
                $resolvers,
            );
        }

        foreach (self::MODULES as $module) {
            if ($site->moduleEnabled($module)) {
                yield Finding::breaking(
                    "`site.modules.{$module}` is on, and the module is removed in 2.0.",
                    "Remove `{$module}` from `site.modules`.",
                );
            }
        }
        if (! is_null($site->config('pubsubhubbub'))) {
            yield Finding::info('The `pubsubhubbub` config is set: PubSubHubbub is removed in 2.0, so it is no longer read.');
        }
    }

    /**
     * Whether Panneau 5 is installed: without it, a reference to a class of the plugin is
     * the 1.x admin's.
     */
    private function hasPanneau5(): bool
    {
        return $this->hasPanneau5 ?? class_exists('Panneau\\Fields\\Slug');
    }

    /**
     * Whether the classes of `Folklore\Panneau\` that a line names are all the plugin's.
     */
    protected function onlyNamesThePlugin(Occurrence $occurrence): bool
    {
        $line = $occurrence->file->lines[$occurrence->line] ?? '';
        foreach (self::PANNEAU_PLUGIN as $class) {
            $line = (string) preg_replace(Site::referencePattern($class), '', $line);
        }

        return preg_match(Site::referencePattern('Folklore\\Panneau\\'), $line) !== 1;
    }
}
