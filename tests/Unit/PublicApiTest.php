<?php

namespace Folklore\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The public API of the package (#211): the classes, interfaces, traits and enums that
 * semver covers. Every other class under `src/Folklore` carries `@internal` in its docblock.
 * This list is the reference of the "Public API" section of docs/architecture.md: a class
 * that joins or leaves the public API changes both.
 *
 * The files are read, not loaded, so that the classes of the modules don't need their
 * packages.
 */
#[Group('core')]
class PublicApiTest extends TestCase
{
    /**
     * @var list<class-string>
     */
    public const PUBLIC_API = [
        // Core: contracts
        'Folklore\\Contracts\\Entities\\Entity',
        'Folklore\\Contracts\\Entities\\HasModel',
        'Folklore\\Contracts\\Entities\\ToEntity',
        'Folklore\\Contracts\\Entities\\HasEntityKey',
        'Folklore\\Contracts\\Repositories\\Entities',
        'Folklore\\Contracts\\Repositories\\QueriesEntities',
        'Folklore\\Contracts\\Repositories\\SearchesEntities',
        'Folklore\\Contracts\\Repositories\\QueryContextResolver',
        'Folklore\\Contracts\\Repositories\\ChecksSlugs',
        'Folklore\\Contracts\\Repositories\\DuplicatesEntities',
        'Folklore\\Contracts\\Eloquent\\HasJsonDataRelations', // deprecated, removed in 3.0
        'Folklore\\Contracts\\Eloquent\\HasJsonDataColumnExtract', // deprecated, removed in 3.0
        // Core: entities, repositories, query, JSON data
        'Folklore\\Entities\\ModelEntity',
        'Folklore\\Repositories\\Entities',
        'Folklore\\Repositories\\Concerns\\ChecksSlugs',
        'Folklore\\Repositories\\Concerns\\DuplicatesEntities',
        'Folklore\\Repositories\\Query\\EntitiesQuery',
        'Folklore\\Repositories\\Query\\Sort',
        'Folklore\\Repositories\\Query\\SortDirection',
        'Folklore\\Eloquent\\JsonDataCast', // deprecated, removed in 3.0
        'Folklore\\Exceptions\\ModuleRequirementMissing',
        // Core: service provider, support, testing
        'Folklore\\ServiceProvider',
        'Folklore\\Support\\RepositoriesServiceProvider',
        'Folklore\\Support\\OffsetPaginator',
        'Folklore\\Support\\Data', // deprecated, removed in 3.0
        'Folklore\\Support\\ShortUuid',
        'Folklore\\Support\\Concerns\\HasTypedEntity',
        'Folklore\\Support\\Concerns\\RegistersBindings',
        'Folklore\\Support\\Concerns\\SerializesEntityModel',
        'Folklore\\Support\\Concerns\\SeedsData',
        'Folklore\\Support\\Concerns\\CommandIsDaemon',
        'Folklore\\Support\\Concerns\\QueriesRelations',
        'Folklore\\Support\\Concerns\\SyncRelations', // deprecated, removed in 3.0
        'Folklore\\Support\\Concerns\\MakesRequests',
        'Folklore\\Testing\\EntitiesRepositoryContractTests',
        // Medias module
        'Folklore\\Contracts\\Entities\\Media',
        'Folklore\\Contracts\\Entities\\Image',
        'Folklore\\Contracts\\Entities\\Video',
        'Folklore\\Contracts\\Entities\\Audio',
        'Folklore\\Contracts\\Entities\\Document',
        'Folklore\\Contracts\\Entities\\MediaFile',
        'Folklore\\Contracts\\Entities\\MediaMetadata',
        'Folklore\\Contracts\\Entities\\ImageMetadata',
        'Folklore\\Contracts\\Entities\\VideoMetadata',
        'Folklore\\Contracts\\Entities\\AudioMetadata',
        'Folklore\\Contracts\\Entities\\DocumentMetadata',
        'Folklore\\Entities\\MediaMetadata',
        'Folklore\\Entities\\ImageMetadata',
        'Folklore\\Entities\\VideoMetadata',
        'Folklore\\Entities\\AudioMetadata',
        'Folklore\\Entities\\DocumentMetadata',
        'Folklore\\Contracts\\Entities\\ImageSize',
        'Folklore\\Contracts\\Repositories\\Medias',
        'Folklore\\Entities\\Media',
        'Folklore\\Entities\\Image',
        'Folklore\\Entities\\Video',
        'Folklore\\Entities\\Audio',
        'Folklore\\Entities\\Document',
        'Folklore\\Entities\\MediaFile',
        'Folklore\\Entities\\ImageSize',
        'Folklore\\Models\\Media',
        'Folklore\\Models\\MediaFile',
        'Folklore\\Repositories\\Medias',
        'Folklore\\Eloquent\\MediaReferences',
        'Folklore\\Http\\Resources\\MediaResource',
        'Folklore\\Http\\Resources\\MediasCollection',
        'Folklore\\Http\\Resources\\ImageSizeResource', // deprecated, removed in 3.0
        'Folklore\\Http\\Resources\\MediaFileResource', // deprecated, removed in 3.0
        'Folklore\\Http\\Resources\\MediaMetadataResource', // deprecated, removed in 3.0
        // Pages module
        'Folklore\\Contracts\\Entities\\Page',
        'Folklore\\Contracts\\Entities\\PageMetadata',
        'Folklore\\Contracts\\Entities\\Pageable',
        'Folklore\\Contracts\\Entities\\Block',
        'Folklore\\Contracts\\Entities\\HasBlocks',
        'Folklore\\Contracts\\Pages\\DeclaresBlockSchema',
        'Folklore\\Contracts\\Pages\\DeclaresBlockFields',
        'Folklore\\Contracts\\Repositories\\Pages',
        'Folklore\\Contracts\\Repositories\\Blocks', // deprecated, removed in 3.0
        'Folklore\\Entities\\Page',
        'Folklore\\Entities\\PageMetadata',
        'Folklore\\Entities\\Block',
        'Folklore\\Entities\\Blocks\\TextBlock',
        'Folklore\\Entities\\Blocks\\HeadingBlock',
        'Folklore\\Entities\\Blocks\\ImageBlock',
        'Folklore\\Entities\\Blocks\\GalleryBlock',
        'Folklore\\Entities\\Blocks\\QuoteBlock',
        'Folklore\\Entities\\Blocks\\ButtonBlock',
        'Folklore\\Entities\\Blocks\\EmbedBlock',
        'Folklore\\Models\\Page',
        'Folklore\\Models\\Block', // deprecated, removed in 3.0
        'Folklore\\Models\\Concerns\\SluggableWithFallback',
        'Folklore\\Repositories\\Pages',
        'Folklore\\Repositories\\Blocks', // deprecated, removed in 3.0
        'Folklore\\Repositories\\Concerns\\GivesBlockIds',
        'Folklore\\Pages\\BlockRegistry',
        'Folklore\\Pages\\BlocksType',
        'Folklore\\Pages\\BlockLevel',
        'Folklore\\Pages\\BlockPaths',
        'Folklore\\Pages\\PageRoutes',
        'Folklore\\Pages\\InvalidBlockSchema',
        // Auth module
        'Folklore\\Contracts\\Entities\\User',
        'Folklore\\Contracts\\Repositories\\Users',
        'Folklore\\Entities\\User',
        'Folklore\\Models\\User',
        'Folklore\\Repositories\\Users',
        // Panneau module (Panneau 5 plugin)
        'Folklore\\Panneau\\BlockTypes',
        'Folklore\\Panneau\\EntitiesRepository',
        'Folklore\\Panneau\\SearchableEntitiesRepository',
        'Folklore\\Panneau\\AdminLocales',
        'Folklore\\Panneau\\Fields\\Blocks',
        'Folklore\\Panneau\\Fields\\Page',
        'Folklore\\Panneau\\Fields\\Pages',
        'Folklore\\Panneau\\Fields\\PageSlug',
        'Folklore\\Panneau\\Fields\\Role',
        'Folklore\\Panneau\\Resources\\Pages',
        'Folklore\\Panneau\\Resources\\Users',
        'Folklore\\Panneau\\Resources\\Medias',
        'Folklore\\Panneau\\Resources\\Concerns\\EditsFields',
        'Folklore\\Panneau\\Resources\\Concerns\\ReadsMediaValues',
        'Folklore\\Panneau\\Policies\\PagePolicy',
        'Folklore\\Panneau\\Policies\\UserPolicy',
        'Folklore\\Panneau\\Policies\\MediaPolicy',
        'Folklore\\Panneau\\Roles\\DefaultRoles',
        'Folklore\\Panneau\\Roles\\UserRoleStore',
        'Folklore\\Panneau\\Auth\\UserStore',
        'Folklore\\Panneau\\Auth\\CreateNewUser',
        'Folklore\\Panneau\\Auth\\ResetUserPassword',
        'Folklore\\Panneau\\Auth\\UpdateUserProfileInformation',
        'Folklore\\Panneau\\Auth\\UpdateUserPassword',
        'Folklore\\Support\\OtherLocales',
        'Folklore\\Testing\\PanneauRepositoryContractTests',
        // HTTP helpers
        'Folklore\\Http\\Resources\\Collection',
        'Folklore\\Http\\Resources\\PaginationResource',
        'Folklore\\Http\\Resources\\LocalizedResource',
        'Folklore\\Http\\Resources\\LocalizedWithFallbackResource',
        // Assets module (deprecated, docs/decisions/0012)
        'Folklore\\Console\\AssetsViewCommand', // deprecated, removed in 3.0
        'Folklore\\Http\\Middleware\\LocalMiddleware', // deprecated, removed in 3.0
        // View composers
        'Folklore\\Composers\\RoutesComposer',
        'Folklore\\Composers\\IntlComposer',
        'Folklore\\Composers\\Concerns\\ComposesIntl',
        // Customer.io module
        'Folklore\\Contracts\\Services\\CustomerIo',
        'Folklore\\Contracts\\Services\\CustomerIo\\Customer',
        'Folklore\\Contracts\\Services\\CustomerIo\\Campaign',
        'Folklore\\Contracts\\Services\\CustomerIo\\CampaignAction',
        'Folklore\\Contracts\\Services\\CustomerIo\\CustomerIdentifiers',
        'Folklore\\Contracts\\Services\\CustomerIo\\CustomerObject',
        'Folklore\\Contracts\\Services\\CustomerIo\\Delivery',
        'Folklore\\Contracts\\Services\\CustomerIo\\DeliveryMessage',
        'Folklore\\Contracts\\Services\\CustomerIo\\HasCustomerData',
        'Folklore\\Contracts\\Services\\CustomerIo\\HasIdentifier',
        'Folklore\\Contracts\\Services\\CustomerIo\\HasSubscriptionPreferences',
        'Folklore\\Contracts\\Services\\CustomerIo\\MessageContent',
        'Folklore\\Contracts\\Services\\CustomerIo\\Newsletter',
        'Folklore\\Contracts\\Services\\CustomerIo\\NewsletterContent',
        'Folklore\\Contracts\\Services\\CustomerIo\\SubscriptionPreference',
        'Folklore\\Contracts\\Services\\CustomerIo\\TransactionalMessage',
        'Folklore\\Contracts\\Entities\\Contact',
        'Folklore\\Contracts\\Entities\\Person',
        'Folklore\\Services\\CustomerIo\\CollectionWithCursor',
        'Folklore\\Services\\CustomerIo\\CustomerObject',
        'Folklore\\Services\\CustomerIo\\Customer',
        'Folklore\\Notifications\\CustomerIoChannel',
        'Folklore\\Notifications\\CustomerIoMessage',
        'Folklore\\Notifications\\CustomerIoObject',
        'Folklore\\Notifications\\CustomerIoWebhook',
        // Google module
        'Folklore\\Contracts\\Services\\Google\\Drive',
        'Folklore\\Contracts\\Services\\Google\\Maps',
        'Folklore\\Contracts\\Services\\Google\\Maps\\Position',
        'Folklore\\Contracts\\Services\\Google\\Places',
        'Folklore\\Contracts\\Services\\Google\\Places\\Location',
        'Folklore\\Contracts\\Services\\Google\\Places\\LocationMetadata',
        'Folklore\\Contracts\\Services\\Google\\Places\\Region',
        'Folklore\\Contracts\\Services\\Google\\Places\\Bounds',
        // Upgrade tooling
        'Folklore\\Rector\\FolkloreSetList',
    ];

    public function test_every_class_is_public_api_or_internal(): void
    {
        $unmarked = [];
        foreach (self::declarations() as $class => $docComment) {
            if (! in_array($class, self::PUBLIC_API, true) && ! self::isInternal($docComment)) {
                $unmarked[] = $class;
            }
        }

        $this->assertSame([], $unmarked, 'These classes are neither in the public API (PublicApiTest::PUBLIC_API) nor marked @internal.');
    }

    public function test_the_public_api_exists_and_is_not_internal(): void
    {
        $declarations = self::declarations();
        $missing = array_values(array_diff(self::PUBLIC_API, array_keys($declarations)));
        $internal = array_values(array_filter(
            self::PUBLIC_API,
            fn (string $class) => isset($declarations[$class]) && self::isInternal($declarations[$class]),
        ));

        $this->assertSame([], $missing, 'These classes of the public API are not in src/Folklore.');
        $this->assertSame([], $internal, 'These classes of the public API are marked @internal.');
        $this->assertSame(array_values(array_unique(self::PUBLIC_API)), self::PUBLIC_API, 'The public API lists a class twice.');
    }

    private static function isInternal(?string $docComment): bool
    {
        return $docComment !== null && preg_match('/^\s*\*?\s*@internal\b/m', $docComment) === 1;
    }

    /**
     * The classes, interfaces, traits and enums declared under src/Folklore, with the
     * docblock of their declaration. Files that declare none (helpers.php, aliases.php)
     * are skipped.
     *
     * @return array<string, string|null>
     */
    private static function declarations(): array
    {
        $directory = dirname(__DIR__, 2).'/src/Folklore';
        $declarations = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $declarations += self::declarationsIn((string) file_get_contents($file->getPathname()));
            }
        }
        ksort($declarations);

        return $declarations;
    }

    /**
     * @return array<string, string|null>
     */
    private static function declarationsIn(string $code): array
    {
        $tokens = token_get_all($code);
        $declarations = [];
        $namespace = '';
        $docComment = null;
        $previous = null;
        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $id = is_array($token) ? $token[0] : null;
            if (in_array($id, [T_WHITESPACE, T_COMMENT], true)) {
                continue;
            }
            if ($id === T_DOC_COMMENT) {
                $docComment = $token[1];

                continue;
            }
            if ($id === T_ATTRIBUTE) {
                // Skip the attribute, which sits between the docblock and the declaration
                for ($depth = 1; $depth > 0 && $i + 1 < $count; $i++) {
                    $next = $tokens[$i + 1];
                    $depth += match (true) {
                        $next === '[', is_array($next) && $next[0] === T_ATTRIBUTE => 1,
                        $next === ']' => -1,
                        default => 0,
                    };
                }

                continue;
            }
            if (in_array($id, [T_FINAL, T_ABSTRACT, T_READONLY], true)) {
                continue;
            }
            if ($id === T_NAMESPACE) {
                $namespace = '';
                for ($i++; $i < $count && $tokens[$i] !== ';' && $tokens[$i] !== '{'; $i++) {
                    if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_NAME_QUALIFIED, T_STRING], true)) {
                        $namespace .= $tokens[$i][1];
                    }
                }
            } elseif (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true) && ! in_array($previous, [T_NEW, T_DOUBLE_COLON], true)) {
                for ($j = $i + 1; $j < $count && ! (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING); $j++);
                if ($j < $count) {
                    $declarations[ltrim($namespace.'\\'.$tokens[$j][1], '\\')] = $docComment;
                }
            }
            $previous = $id;
            $docComment = null;
        }

        return $declarations;
    }
}
