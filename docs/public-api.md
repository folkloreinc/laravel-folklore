# Public API of 2.0

- Status: **decided** on 2026-12-02 and **implemented** in 2.0.0-alpha.20 ([#211](https://github.com/folkloreinc/laravel-folklore/issues/211)): the removals in [#247](https://github.com/folkloreinc/laravel-folklore/pull/247), the marking (`@internal`, `final`, `@deprecated`), the allow-list test and the list in `docs/architecture.md` in [#248](https://github.com/folkloreinc/laravel-folklore/pull/248). This document records the decisions and their reasons; the reference for the public API is now the list of `tests/Unit/PublicApiTest.php`, mirrored in [architecture.md](architecture.md#public-api). What is left waits for laravel-panneau: see [Coordinated with laravel-panneau](#coordinated-with-laravel-panneau). The tables below are as decided, at the commits read; `Panneau/Fields/BlockLookups.php` has since been removed ([#218](https://github.com/folkloreinc/laravel-folklore/issues/218)).
- Read at `v2.x` `2220382`, checked again at `284b8aa` (2026-12-02), which adds no file, and reviewed against the projects that run 2.x. Every one of the 269 PHP files under `src/Folklore` appears once below.
- **The rule.** The public API is as small as possible: a class or method is public only when the docs or a stub tell a site to use it, or a site uses it; everything else is `@internal`. 2.0 is the major where things go: what decisions/0012 removes is removed now, not deprecated.

Semver covers the public API only. Today nothing marks it: 3 files carry `@internal`, so a 2.0.0 tag would put the upgrade tooling, the helpers and the modules that 2.0 drops under semver. This document settles, module by module, what is public API at 2.0.0, what is `@internal`, and what is still to remove.

Categories: **PUBLIC** (semver-covered API that sites implement, extend, call, bind or configure), **INTERNAL** (`@internal`: plumbing a site has no reason to touch), **DEPRECATED-1.x** (public but frozen, kept for 1.x until 3.0), **REMOVE** (a module decisions/0012 drops, still shipping). "final?" says whether the class could be `final`: "yes" means no extension point is intended and nothing in `src/stubs` or `docs` extends it; for 1.x classes, `final` before 3.0 could break a site subclass, so they say "3.0". Q*n* refers to the decisions in [Decided](#decided). "1.x" means the file exists on `v1.1`; the other files are new in 2.0.

## Counts

| Category | Files |
|---|---|
| PUBLIC | 157 |
| INTERNAL | 81 |
| DEPRECATED-1.x | 13 |
| REMOVE | 18 |
| **Total** | **269** |

Already carrying `@internal` (3): `Panneau/Fields/BlockLookups.php`, `Panneau/Fields/LegacyPageSlug.php`, `Upgrade/SchemaNode.php`. `BlockLookups` is removed ([#218](https://github.com/folkloreinc/laravel-folklore/issues/218)); the other two stay INTERNAL.

## Classes by module

### Core: contracts

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Contracts/Entities/Entity.php` | PUBLIC | n/a | The root entity contract; `entity-contract.stub` extends it; architecture.md "Entities". |
| `Contracts/Entities/HasModel.php` | PUBLIC | n/a | Implemented by site entities to expose their model; read by the JSON data unwrapper (ServiceProvider.php:207) and the Panneau adapter. |
| `Contracts/Entities/ToEntity.php` | PUBLIC | n/a | Implemented by site models (`model.stub` of folklore:install writes `toEntity()`). |
| `Contracts/Entities/HasEntityKey.php` | PUBLIC | n/a | Implemented by site models whose public id isn't their key (decisions/0015, architecture.md "Entities"). |
| `Contracts/Repositories/Entities.php` | PUBLIC | n/a | The repository contract; `repository-contract*.stub` extend it. |
| `Contracts/Repositories/QueriesEntities.php` | PUBLIC | n/a | The typed query contract (`queryEntities()`); the Panneau adapter needs it (architecture.md "Repositories"). |
| `Contracts/Repositories/SearchesEntities.php` | PUBLIC | n/a | Opt-in contract a site repository implements to be searchable in Panneau (architecture.md "Repository adapter"). |
| `Contracts/Repositories/QueryContextResolver.php` | PUBLIC | n/a | Sites bind their tenant resolver to it (architecture.md "Global query context", decisions/0014). |
| `Contracts/Repositories/ChecksSlugs.php` | PUBLIC | n/a | Opt-in contract for unique slugs through Panneau (architecture.md "Repository adapter"). |
| `Contracts/Repositories/DuplicatesEntities.php` | PUBLIC | n/a | Opt-in contract for Panneau's duplicate (decisions/0027). |
| `Contracts/Eloquent/HasJsonDataRelations.php` | DEPRECATED-1.x | n/a | 1.x JSON declaration, replaced by `jsonDataSchema()`; kept until 3.0 (json-data.md:13, :162). Not yet `@deprecated`. |
| `Contracts/Eloquent/HasJsonDataColumnExtract.php` | DEPRECATED-1.x | n/a | Same as `HasJsonDataRelations` (json-data.md:13). Not yet `@deprecated`. |

### Core: entities, repositories, query, JSON data

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Entities/ModelEntity.php` | PUBLIC | no (abstract base) | Typed base entity; `entity-model.stub` extends it (architecture.md "Entities", decisions/0015). |
| `Entities/Concerns/IdentifiedByEntityKey.php` | INTERNAL | n/a (trait) | New in 2.0; only used by the package's entities (ModelEntity, Page, User, organisations) for `entityKeyOf()`; not documented. |
| `Repositories/Entities.php` | PUBLIC | no (abstract base) | Base class of every site repository; `repository*.stub` extend it; its protected API is the 1.x extension surface (decisions/0003, current-state.md "Repositories"). See method level. |
| `Repositories/Concerns/ChecksSlugs.php` | PUBLIC | n/a (trait) | Q2. architecture.md:224 tells sites to opt in with this trait and override `getSlugColumn()`/`newSlugQuery()`. |
| `Repositories/Concerns/DuplicatesEntities.php` | PUBLIC | n/a (trait) | Q2. architecture.md:226 and decisions/0027 tell sites to opt in with it and override `prepareDuplicate()`. |
| `Repositories/Query/EntitiesQuery.php` | PUBLIC | already final | Parameter of `QueriesEntities::queryEntities()`; sites build it (architecture.md "Repositories"). |
| `Repositories/Query/Sort.php` | PUBLIC | already final | Part of `EntitiesQuery` (architecture.md "Repositories"). |
| `Repositories/Query/SortDirection.php` | PUBLIC | n/a (enum) | Part of `Sort` (architecture.md "Repositories"). |
| `Repositories/Query/JsonPath.php` | INTERNAL | already final | Decided (Q6): only `Repositories\Pages::dataColumn()` uses it. |
| `Eloquent/JsonDataCast.php` | DEPRECATED-1.x | no (1.x, sites may subclass) | `@deprecated` subclass of laravel-json-data's cast that keeps the 1.x macros; removed in 3.0 (decisions/0021). |
| `Eloquent/aliases.php` | DEPRECATED-1.x | n/a (file) | Class aliases of the 1.x names moved to laravel-json-data; deprecated, removed in 3.0 (autoloaded by composer.json `files`). |
| `Eloquent/LegacyJsonDataDeclarations.php` | INTERNAL | already final | Plumbing: only ServiceProvider.php:203 feeds it to `JsonData::declareUsing()`; already `@deprecated` (goes with the 1.x declarations in 3.0). |
| `Eloquent/SiteLocaleResolver.php` | INTERNAL | already final | Only bound by ServiceProvider.php:201 as laravel-json-data's `LocaleResolver`; a site rebinds the contract, not this class (json-data.md:43 documents the behaviour). |
| `Exceptions/ModuleRequirementMissing.php` | PUBLIC | yes | Name settled in decisions/0014; thrown at boot (ServiceProvider.php:185), architecture.md "Configuration and modules". |

### Core: service provider, support, helpers, testing

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `ServiceProvider.php` | PUBLIC | yes (decided) | Decided (Q9): its name is in package discovery and sites' provider lists. Public: `MODULES`, `MAKE_STUBS`, `moduleEnabled()`; its `boot*()`, `register*()` and `checkModuleRequirements()` are `@internal`. |
| `Support/helpers.php` | PUBLIC | n/a (file) | `to_entity()`, `to_id()` (architecture.md:85, decisions/0003). Its `array_is_list()` polyfill is dead on PHP 8.3 (current-state.md:169). |
| `Support/RepositoriesServiceProvider.php` | PUBLIC | no (sites extend it) | 1.x base class: a site's provider extends it and fills `$repositories` (architecture.md:117). |
| `Support/OffsetPaginator.php` | PUBLIC | no (1.x) | Returned by `get()` with `offset_paginator`; listed by decisions/0012 ("Changed") and ModuleUsage (`http`). |
| `Support/Data.php` | DEPRECATED-1.x | no (1.x) | 1.x static helpers (`reducePaths()`, `setPaths()`…), no longer used by `SeedsData`: `@deprecated`, removed in 3.0, a copy of laravel-json-data's path matcher (decisions/0028, #220). |
| `Support/Csv.php` | INTERNAL | no (1.x; yes in 3.0) | Guiding rule: no doc or stub names it, and no site uses it. The `csv` response macro is the API. |
| `Support/ShortUuid.php` | PUBLIC | already final | 1.x helper with no caller in src (tests only); kept with Support (decisions/0012). |
| `Support/Concerns/HasTypedEntity.php` | PUBLIC | n/a (trait) | Used on site models (`$entitiesByType`); architecture.md:85, decisions/0003. |
| `Support/Concerns/SerializesEntityModel.php` | PUBLIC | n/a (trait) | Used by site jobs; payload kept (decisions/0012, architecture.md:85). |
| `Support/Concerns/SeedsData.php` | PUBLIC | n/a (trait) | Used by site seeders (upgrade.md:78 names it for `createFromPath()`); decisions/0012 keeps the Support concerns. |
| `Support/Concerns/CommandIsDaemon.php` | PUBLIC | n/a (trait) | No caller in src: for site commands run as daemons (`daemon:restart`); decisions/0012 keeps it. |
| `Support/Concerns/QueriesRelations.php` | PUBLIC | n/a (trait) | Unused in src, used by site repositories (CHANGELOG [Unreleased] "Fixed", decisions/0015:23); decisions/0012 keeps it. |
| `Support/Concerns/SyncRelations.php` | DEPRECATED-1.x | n/a (trait) | Decided (Q8): `@deprecated`, removed in 3.0; unused in the package. |
| `Support/Concerns/MakesRequests.php` | PUBLIC | n/a (trait) | 1.x; used by CustomerIo Client, Google Drive and Maps; kept with the Support concerns (decisions/0012). Q8. |
| `Support/Concerns/RegistersBindings.php` | PUBLIC | n/a (trait) | Review (2.x projects): urbania.ca's service provider uses it. |
| `Support/Concerns/AttachToMacroable.php` | INTERNAL | n/a (trait) | Decided (Q8): only `UrlGeneratorMixin` uses it. |
| `Testing/EntitiesRepositoryContractTests.php` | PUBLIC | n/a (trait) | Contract tests for site repositories (AGENTS.md "Development", architecture.md "Testing"). |

### Core: console commands (the CLI name and options are the API, not the class)

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Console/DaemonRestartCommand.php` | INTERNAL | yes | CLI `daemon:restart` kept in the core (decisions/0012); class registered only by ServiceProvider.php:435. |
| `Console/InstallCommand.php` | INTERNAL | yes | CLI `folklore:install` (architecture.md:347); class registered only by ServiceProvider.php:436. |
| `Console/EntityMakeCommand.php` | INTERNAL | yes | CLI `make:entity` (architecture.md:94); registered in local env only (ServiceProvider.php:669). |
| `Console/EntityContractMakeCommand.php` | INTERNAL | yes | CLI `make:entity-contract`; local env only. Its `@deprecated` is on the dead `$defaultName` property (line 24), not the command. |
| `Console/EntityModelMakeCommand.php` | INTERNAL | yes | CLI `make:entity-model`; local env only. Same dead `$defaultName` (line 25). |
| `Console/RepositoryMakeCommand.php` | INTERNAL | yes | CLI `make:repository`; local env only. Same dead `$defaultName` (line 26). |
| `Console/RepositoryContractMakeCommand.php` | INTERNAL | yes | CLI `make:repository-contract`; local env only. Same dead `$defaultName` (line 26). |
| `Console/GeneratorCommand.php` | INTERNAL | no (abstract base of the 4 make commands) | Only extended by the package's `make:*` commands. |

### Medias module

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Contracts/Entities/Media.php` | PUBLIC | n/a | 1.x entity contract, implemented by `Entities\Media`; sites type-hint it. |
| `Contracts/Entities/Image.php` | PUBLIC | n/a | 1.x entity contract (Page::image(), MediaResource). |
| `Contracts/Entities/Video.php` | PUBLIC | n/a | 1.x entity contract. |
| `Contracts/Entities/Audio.php` | PUBLIC | n/a | 1.x entity contract. |
| `Contracts/Entities/Document.php` | PUBLIC | n/a | 1.x entity contract. |
| `Contracts/Entities/MediaFile.php` | PUBLIC | n/a | 1.x entity contract (`Media::files()`). |
| `Contracts/Entities/MediaMetadata.php` | PUBLIC | n/a | 1.x entity contract (`Media::metadata()`). |
| `Contracts/Entities/ImageMetadata.php` | PUBLIC | n/a | 1.x entity contract. |
| `Contracts/Entities/VideoMetadata.php` | PUBLIC | n/a | 1.x entity contract. |
| `Contracts/Entities/AudioMetadata.php` | PUBLIC | n/a | 1.x entity contract. |
| `Contracts/Entities/DocumentMetadata.php` | PUBLIC | n/a | 1.x entity contract. |
| `Contracts/Entities/ImageSize.php` | PUBLIC | n/a | 1.x entity contract (`Image::sizes()`). |
| `Contracts/Repositories/Medias.php` | PUBLIC | n/a | Bound by the medias module (ServiceProvider.php:246); sites inject it. |
| `Entities/Media.php` | PUBLIC | no (1.x, sites extend) | 1.x entity; sites read its protected `$model`, `$files`, `$metadata` (decisions/0003). See method level. |
| `Entities/Image.php` | PUBLIC | no (1.x) | 1.x entity; `setFilters()` is `@deprecated` (Image.php:127), the class is not. |
| `Entities/Video.php` | PUBLIC | no (1.x) | 1.x entity, chosen by `Models\Media::$entitiesByType`. |
| `Entities/Audio.php` | PUBLIC | no (1.x) | 1.x entity. |
| `Entities/Document.php` | PUBLIC | no (1.x) | 1.x entity. |
| `Entities/MediaFile.php` | PUBLIC | no (1.x) | 1.x entity. |
| `Entities/MediaMetadata.php` | PUBLIC | no (1.x) | Review (2.x projects): urbania.ca extends it (`app/Entities/Medias/`). |
| `Entities/ImageMetadata.php` | PUBLIC | no (1.x) | Review (2.x projects): urbania.ca extends it (`app/Entities/Medias/`). |
| `Entities/VideoMetadata.php` | PUBLIC | no (1.x) | Review (2.x projects): urbania.ca extends it (`app/Entities/Medias/`). |
| `Entities/AudioMetadata.php` | PUBLIC | no (1.x) | Review (2.x projects): urbania.ca extends it (`app/Entities/Medias/`). |
| `Entities/DocumentMetadata.php` | PUBLIC | no (1.x) | Review (2.x projects): urbania.ca extends it (`app/Entities/Medias/`). |
| `Entities/ImageSize.php` | PUBLIC | no (1.x) | 1.x; sites call `new ImageSize($image, $size, $format)` (CHANGELOG alpha.19 "Fixed"); decisions/0024. Its 2.0 protected `legacy*()`/`variant()` helpers: see method level. |
| `Models/Media.php` | PUBLIC | no (sites extend it) | Set in `mediatheque.models` (ServiceProvider.php:294); architecture.md "Medias module": a site with its own models extends it. |
| `Models/MediaFile.php` | PUBLIC | no (sites extend it) | Same as `Models\Media` (ServiceProvider.php:294). |
| `Repositories/Medias.php` | PUBLIC | no (sites extend it) | Bound by the module; 1.x protected download hooks (`downloadFile()`, `isAllowedDownloadUrl()`…) existed in 1.1. Rector `MediasRepositoryConstructorRector` exists because sites subclass it. |
| `Eloquent/MediaReferences.php` | PUBLIC | no | Decided (Q7, corrected): extensible. urbania.ca extends it (its `prepare()` saves the medias it is given) and binds its subclass; sites map keys with `->using(MediaReferences::class)`. |
| `Eloquent/MediaUsagesSync.php` | INTERNAL | already final | Plumbing: set by ServiceProvider.php:222 on `JsonData::syncUsing()`, also used by Upgrade. |
| `Http/Resources/MediaResource.php` | PUBLIC | no (sites extend it) | Sites subclass it (Rector `MediaResourceSubclassRector`, upgrade.md "The Rector rules"); architecture.md "Medias module". |
| `Http/Resources/MediasCollection.php` | PUBLIC | no (1.x) | 1.x collection of `MediaResource`; listed in ModuleUsage (`medias`). |
| `Http/Resources/ImageSizeResource.php` | DEPRECATED-1.x | no (1.x) | Only the legacy (1.1) shape of `MediaResource` uses it (MediaResource.php:105); goes with `site.medias.resource = legacy` in 3.0. |
| `Http/Resources/MediaFileResource.php` | DEPRECATED-1.x | no (1.x) | Only the legacy shape uses it (MediaResource.php:111-114). |
| `Http/Resources/MediaMetadataResource.php` | DEPRECATED-1.x | no (1.x) | Only the legacy shape uses it (MediaResource.php:102). |

### Pages module

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Contracts/Entities/Page.php` | PUBLIC | n/a | folklore:install writes `App\Contracts\Entities\Page extends` it (InstallCommand.php:153). |
| `Contracts/Entities/PageMetadata.php` | PUBLIC | n/a | 1.x entity contract (`Pageable::metadata()`). |
| `Contracts/Entities/Pageable.php` | PUBLIC | n/a | 1.x contract, extended by `Page`. |
| `Contracts/Entities/Block.php` | PUBLIC | n/a | Contract of block entities, implemented by `Entities\Block` and returned by `BlockRegistry::toEntity()`. |
| `Contracts/Entities/HasBlocks.php` | PUBLIC | n/a | Read by the `Blocks` field for any entity with blocks (architecture.md:289). |
| `Contracts/Pages/DeclaresBlockSchema.php` | PUBLIC | n/a | Implemented by every block type class of `site.blocks.types` (CHANGELOG, decisions/0023). |
| `Contracts/Pages/DeclaresBlockFields.php` | PUBLIC | n/a | Implemented by block types that declare their admin fields (architecture.md:344, decisions/0025). |
| `Contracts/Repositories/Pages.php` | PUBLIC | n/a | folklore:install writes `App\Contracts\Repositories\Pages extends` it (InstallCommand.php:160); architecture.md:265. |
| `Contracts/Repositories/Blocks.php` | DEPRECATED-1.x | n/a | Contract of the `@deprecated` blocks repository (blocks moved into the page's JSON, decisions/0023). Not yet `@deprecated` itself. |
| `Entities/Page.php` | PUBLIC | no (install extends it) | folklore:install writes `App\Entities\Page extends` it (InstallCommand.php:154). |
| `Entities/PageMetadata.php` | PUBLIC | no (1.x) | 1.x entity. |
| `Entities/Block.php` | PUBLIC | no (base class) | Base class of block types; a type extends it and overrides `blockSchema()` (decisions/0023, CHANGELOG). |
| `Entities/Blocks/TextBlock.php` | PUBLIC | no (install extends it) | Standard block type; folklore:install writes a site subclass (InstallCommand.php:170), architecture.md:344. |
| `Entities/Blocks/HeadingBlock.php` | PUBLIC | no (install extends it) | Same as `TextBlock`. |
| `Entities/Blocks/ImageBlock.php` | PUBLIC | no (install extends it) | Same as `TextBlock`. |
| `Entities/Blocks/GalleryBlock.php` | PUBLIC | no (install extends it) | Same as `TextBlock`. |
| `Entities/Blocks/QuoteBlock.php` | PUBLIC | no (install extends it) | Same as `TextBlock`. |
| `Entities/Blocks/ButtonBlock.php` | PUBLIC | no (install extends it) | Same as `TextBlock`. |
| `Entities/Blocks/EmbedBlock.php` | PUBLIC | no (install extends it) | Same as `TextBlock`. |
| `Entities/Blocks/Concerns/ReadsBlockData.php` | INTERNAL | n/a (trait) | Decided (Q4): site block types read `data()`; the helpers stay the standard types'. |
| `Models/Page.php` | PUBLIC | no (install extends it) | folklore:install writes `App\Models\Page extends` it (InstallCommand.php:155); `site.pages.model`. |
| `Models/Block.php` | DEPRECATED-1.x | no (1.x) | Already `@deprecated` (Block.php:17): kept for folklore:upgrade, removed in 3.0. |
| `Models/Concerns/SluggableWithFallback.php` | PUBLIC | n/a (trait) | 1.x trait of `Models\Page`, also usable by site models; not documented. |
| `Repositories/Pages.php` | PUBLIC | no (install extends it) | folklore:install writes `App\Repositories\Pages extends` it (InstallCommand.php:161). See method level. |
| `Repositories/Blocks.php` | DEPRECATED-1.x | no (1.x) | Already `@deprecated` (Blocks.php:11); removed in 3.0. |
| `Repositories/Concerns/GivesBlockIds.php` | PUBLIC | n/a (trait) | Q2. upgrade.md:279 and json-data.md:151 tell a repository of a model with blocks to use it. |
| `Pages/BlockRegistry.php` | PUBLIC | yes | Docs tell sites to call `app(BlockRegistry::class)->toEntities()` / `listSchema()` (upgrade.md:279-286, decisions/0026). Singleton (ServiceProvider.php:253); no doc extends it. |
| `Pages/BlocksType.php` | PUBLIC | yes | Decided (Q1): public and `final`, its constructor and plumbing methods `@internal`. Returned by `Json::blocks()`; json-data.md tells sites to call `onlyTypes()`, `exceptTypes()`, `depth()`. |
| `Pages/BlockLevel.php` | PUBLIC | already final | Decided (Q1): public, its constructor and `exceeded()` `@internal`. Parameter of `DeclaresBlockSchema::blockSchema()`; sites call `$level->blocks()`. |
| `Pages/BlockPaths.php` | PUBLIC | already final | Decided (Q1): public with `of()` and `map()` only, the rest `@internal`: a site calls them. |
| `Pages/PageRoutes.php` | PUBLIC | yes | Gives the URLs of pages from `site.pages.routes` (architecture.md:165); static helpers a site may call; nothing extends it. |
| `Pages/InvalidBlockSchema.php` | PUBLIC | yes | Exception a save can throw through `BlockPaths::of()` (GivesBlockIds), and folklore:upgrade reports (CHANGELOG alpha.18); sites may catch it. |
| `Pages/PagesModelsDiscovery.php` | INTERNAL | yes | Plumbing: only ServiceProvider.php:232 passes it to `JsonReferencesRewriteCommand::discoverUsing()`. |

### Auth module

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Contracts/Entities/User.php` | PUBLIC | n/a | folklore:install writes `App\Contracts\Entities\User extends` it (InstallCommand.php:174). |
| `Contracts/Repositories/Users.php` | PUBLIC | n/a | Bound by the auth module (ServiceProvider.php:240), used by the `repository` auth provider; install extends it. |
| `Entities/User.php` | PUBLIC | no (install extends it) | folklore:install writes `App\Entities\User extends` it (InstallCommand.php:175). |
| `Models/User.php` | PUBLIC | no (install extends it) | folklore:install writes `App\Models\User extends` it (InstallCommand.php:176). |
| `Repositories/Users.php` | PUBLIC | no (install extends it) | folklore:install writes `App\Repositories\Users extends` it (InstallCommand.php:182). See method level. |
| `Console/UsersCreateCommand.php` | INTERNAL | yes | CLI `users:create` is the API (architecture.md, config/site.php); class registered only by ServiceProvider.php:458. |

### Panneau module (Panneau 5 plugin)

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Panneau/PanneauServiceProvider.php` | INTERNAL | yes | Registered only by ServiceProvider.php:149 when the module is on; sites don't register or extend it. |
| `Panneau/EntitiesRepository.php` | PUBLIC | no | Decided (Q3, corrected): public and extensible. machine extends it for aggregates, and calls `scoped()` and `toEntitiesQuery()`; urbania.media extends it for duplication. |
| `Panneau/SearchableEntitiesRepository.php` | PUBLIC | no | Decided (Q3, corrected): public and extensible, extends `EntitiesRepository`. machine extends it. |
| `Panneau/BlockTypes.php` | PUBLIC | yes | Sites register their block types with `app(BlockTypes::class)->register()` (architecture.md:253, decisions/0022). |
| `Panneau/AdminLocales.php` | PUBLIC | already final | `AdminLocales::current()` is documented API (CHANGELOG [Unreleased], architecture.md:183); a site's own resource reads it. |
| `Panneau/Fields/Blocks.php` | PUBLIC | no (sites extend it) | Documented field; architecture.md:299-309 shows a site subclass overriding `blockTypes()`. See method level. |
| `Panneau/Fields/Page.php` | PUBLIC | no (Pages extends it) | Documented field (architecture.md:288). |
| `Panneau/Fields/Pages.php` | PUBLIC | yes | Documented field (architecture.md:288); nothing extends it. |
| `Panneau/Fields/PageSlug.php` | PUBLIC | no (Q10) | Documented field (architecture.md:295); `LegacyPageSlug` relays to it. See method level. |
| `Panneau/Fields/Role.php` | PUBLIC | no | Field of the `Users` resource (architecture.md:341, `Fields\Role`); a site's users resource uses it. |
| `Panneau/Fields/BlockLookups.php` | REMOVE | already final | Removed ([#218](https://github.com/folkloreinc/laravel-folklore/issues/218)): Panneau's `ItemSerializer` finds the relations and media of blocks, within the scope of the request. |
| `Panneau/Fields/LegacyPageSlug.php` | INTERNAL | already final | Already `@internal` and `@deprecated`: 1.x admin compatibility of `PageSlug::setRoutesResolver()`. |
| `Panneau/Resources/Pages.php` | PUBLIC | no (install extends it) | folklore:install writes `App\Panneau\Resources\Pages extends` it (InstallCommand.php:166); architecture.md:313-343. See method level. |
| `Panneau/Resources/Users.php` | PUBLIC | no (install extends it) | Same (InstallCommand.php:187). |
| `Panneau/Resources/Medias.php` | PUBLIC | no (install extends it) | Same (InstallCommand.php:190). |
| `Panneau/Resources/Concerns/EditsFields.php` | PUBLIC | n/a (trait) | `insertAfter()`, `insertBefore()`, `replaceField()`, `withoutFields()`, `localized()` documented for site resources (architecture.md:343). |
| `Panneau/Policies/PagePolicy.php` | PUBLIC | no | folklore:install wires `Gate::policy(..., PagePolicy::class)` (InstallCommand.php:437-442); architecture.md:345. |
| `Panneau/Policies/UserPolicy.php` | PUBLIC | no | Same. |
| `Panneau/Policies/MediaPolicy.php` | PUBLIC | no | Same. |
| `Panneau/Roles/DefaultRoles.php` | PUBLIC | already final | `DefaultRoles::ROLES` referenced by `panneau-provider.stub`:17 and architecture.md:345. |
| `Panneau/Roles/UserRoleStore.php` | PUBLIC | no | Named in `panneau.roles.store` (panneau-provider.stub:18, architecture.md:345); a site may extend it for another column. |
| `Support/OtherLocales.php` | PUBLIC | already final | Decided (Q5): public with `keep()` only (its only public method). |
| `Testing/PanneauRepositoryContractTests.php` | PUBLIC | n/a (trait) | Contract tests for a site repository through the adapter (architecture.md:225). |

### HTTP module and 1.x HTTP helpers

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Routing/UrlGeneratorMixin.php` | INTERNAL | no (1.x; yes in 3.0) | Plumbing: only ServiceProvider.php:486 attaches `routeForReactRouter`; the macro is the API (decisions/0012). |
| `Http/Resources/Collection.php` | PUBLIC | no (1.x) | 1.x base `ResourceCollection` with pagination info; extended by `MediasCollection`, usable by sites. |
| `Http/Resources/PaginationResource.php` | PUBLIC | no (1.x) | Review (2.x projects): urbania.ca uses it in a resource. |
| `Http/Resources/LocalizedResource.php` | PUBLIC | no (1.x) | 1.x resource for site APIs; unused in src. |
| `Http/Resources/LocalizedWithFallbackResource.php` | PUBLIC | no (1.x) | 1.x resource for site APIs; unused in src. |

### Assets module (deprecated, decisions/0012)

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Console/AssetsViewCommand.php` | DEPRECATED-1.x | yes | CLI `assets:view` is deprecated until Vite helpers replace it (decisions/0012); class registered only by ServiceProvider.php:452, so the class itself can be `@internal final`. |
| `Http/Middleware/LocalMiddleware.php` | DEPRECATED-1.x | no (1.x) | Deprecated by decisions/0012; pushed by ServiceProvider.php:662 in local env; listed in ModuleUsage (`assets`). Not yet `@deprecated`. |

### View composers (kept, decisions/0012)

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Composers/RoutesComposer.php` | PUBLIC | no (abstract; sites extend) | 1.x abstract composer: a site extends it and lists `$routes`; kept by decisions/0012. |
| `Composers/IntlComposer.php` | PUBLIC | no (1.x) | 1.x composer a site registers; kept by decisions/0012. |
| `Composers/Concerns/ComposesRoutes.php` | INTERNAL | n/a (trait) | Guiding rule: no doc or stub names it, and no site uses it. `RoutesComposer`, which sites extend, uses it. |
| `Composers/Concerns/ComposesIntl.php` | PUBLIC | n/a (trait) | 1.x trait of `IntlComposer`, usable by site composers. |

### Customer.io module

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Contracts/Services/CustomerIo.php` | PUBLIC | n/a | The service contract, aliased to the client (ServiceProvider.php:365); sites inject it. |
| `Contracts/Services/CustomerIo/Customer.php` | PUBLIC | n/a | Return type of the contract; extends `Contact`. |
| `Contracts/Services/CustomerIo/Campaign.php` | PUBLIC | n/a | Return type of the contract. |
| `Contracts/Services/CustomerIo/CampaignAction.php` | PUBLIC | n/a | Return type of the contract. |
| `Contracts/Services/CustomerIo/CustomerIdentifiers.php` | PUBLIC | n/a | Part of `Delivery`. |
| `Contracts/Services/CustomerIo/CustomerObject.php` | PUBLIC | n/a | Return type of the contract. |
| `Contracts/Services/CustomerIo/Delivery.php` | PUBLIC | n/a | Return type of the contract. |
| `Contracts/Services/CustomerIo/DeliveryMessage.php` | PUBLIC | n/a | Return type of the contract. |
| `Contracts/Services/CustomerIo/HasCustomerData.php` | PUBLIC | n/a | Implemented by site entities to give their Customer.io attributes (read by Client.php). |
| `Contracts/Services/CustomerIo/HasIdentifier.php` | PUBLIC | n/a | Implemented by site entities to give their Customer.io id (read by Client.php). |
| `Contracts/Services/CustomerIo/HasSubscriptionPreferences.php` | PUBLIC | n/a | Implemented by site entities; read by Client.php. |
| `Contracts/Services/CustomerIo/MessageContent.php` | PUBLIC | n/a | Parent of the message contracts. |
| `Contracts/Services/CustomerIo/Newsletter.php` | PUBLIC | n/a | Return type of the contract. |
| `Contracts/Services/CustomerIo/NewsletterContent.php` | PUBLIC | n/a | Return type of the contract. |
| `Contracts/Services/CustomerIo/SubscriptionPreference.php` | PUBLIC | n/a | Part of `Customer`. |
| `Contracts/Services/CustomerIo/TransactionalMessage.php` | PUBLIC | n/a | Return type of the contract. |
| `Contracts/Entities/Contact.php` | PUBLIC | n/a | Decided (Q11): kept, `CustomerIo\Customer extends Contact` and the client reads it; decisions/0012 is amended. |
| `Contracts/Entities/Person.php` | PUBLIC | n/a | Decided (Q11): kept, parent of `Contact`, read by the client; decisions/0012 is amended. |
| `Contracts/Entities/Contactable.php` | REMOVE | n/a | Decided (Q11): nothing implements or reads it; removed before the RC, and `folklore:upgrade --check` reports a site that implements it. |
| `Services/CustomerIo/Client.php` | INTERNAL | no (1.x; yes in 3.0) | Guiding rule: no doc or stub names it, and no site uses it. Bound to the `CustomerIo` contract, which sites inject. |
| `Services/CustomerIo/CollectionWithCursor.php` | PUBLIC | no (1.x) | Return type in the `CustomerIo` contract's signatures. |
| `Services/CustomerIo/MailTransport.php` | INTERNAL | no (1.x; yes in 3.0) | Plumbing: only built by the `customerio` mailer in ServiceProvider.php:472-477; the mailer name is the API. |
| `Services/CustomerIo/Customer.php` | PUBLIC | no (1.x) | Review (2.x projects): two projects build it in a Customer.io export job. |
| `Services/CustomerIo/Campaign.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Client.php; sites get the contract. |
| `Services/CustomerIo/CampaignAction.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Client.php. |
| `Services/CustomerIo/CustomerIdentifiers.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Client.php/Delivery. |
| `Services/CustomerIo/CustomerObject.php` | PUBLIC | no (1.x) | Decided (Q13): a client site builds it to export objects to Customer.io. |
| `Services/CustomerIo/Delivery.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Client.php. |
| `Services/CustomerIo/DeliveryMessage.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Client.php. |
| `Services/CustomerIo/MessageContent.php` | INTERNAL | no (base of 3 value objects) | Base of DeliveryMessage, CampaignAction, NewsletterContent. |
| `Services/CustomerIo/Newsletter.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Client.php. |
| `Services/CustomerIo/NewsletterContent.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Client.php. |
| `Services/CustomerIo/SubscriptionPreference.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by `Customer`. |
| `Services/CustomerIo/TransactionalMessage.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Client.php. |
| `Notifications/CustomerIoChannel.php` | PUBLIC | no (1.x) | Sites put it in a notification's `via()`; the channel is kept by decisions/0012. |
| `Notifications/CustomerIoMessage.php` | PUBLIC | no (1.x) | Built by a site notification's `toCustomerIo()`. |
| `Notifications/CustomerIoObject.php` | PUBLIC | no (1.x) | Built by a site notification's `toCustomerIo()` (handled by CustomerIoChannel). |
| `Notifications/CustomerIoWebhook.php` | PUBLIC | no (1.x) | Built by a site notification (`CustomerIoWebhook::fromId()`), handled by CustomerIoChannel. |

### Google module

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Contracts/Services/Google/Drive.php` | PUBLIC | n/a | Aliased to the service (ServiceProvider.php:385); upgrade --check names it (CHANGELOG alpha.19). |
| `Contracts/Services/Google/Maps.php` | PUBLIC | n/a | Aliased to the service (ServiceProvider.php:395). |
| `Contracts/Services/Google/Maps/Position.php` | PUBLIC | n/a | Return type of `Maps`. |
| `Contracts/Services/Google/Places.php` | PUBLIC | n/a | Aliased to the service (ServiceProvider.php:390). |
| `Contracts/Services/Google/Places/Location.php` | PUBLIC | n/a | Return type of `Places`. |
| `Contracts/Services/Google/Places/LocationMetadata.php` | PUBLIC | n/a | Part of `Location`. |
| `Contracts/Services/Google/Places/Region.php` | PUBLIC | n/a | Return type of `Places`. |
| `Contracts/Services/Google/Places/Bounds.php` | PUBLIC | n/a | Part of `Region`. |
| `Contracts/Services/Google/Places/LocationType.php` | REMOVE | n/a | Decided (Q12): an empty interface that nothing implements or reads; removed before the RC, and `folklore:upgrade --check` reports a site that implements it. |
| `Services/Google/Drive.php` | INTERNAL | no (1.x; yes in 3.0) | Guiding rule: no doc or stub names it, and no site uses it. Bound to the `Drive` contract. |
| `Services/Google/Maps.php` | INTERNAL | no (1.x; yes in 3.0) | Guiding rule: no doc or stub names it, and no site uses it. Bound to the `Maps` contract. |
| `Services/Google/Places.php` | INTERNAL | no (1.x; yes in 3.0) | Guiding rule: no doc or stub names it, and no site uses it. Bound to the `Places` contract; to be rewritten on Laravel's HTTP client (decisions/0012). |
| `Services/Google/Maps/Position.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Maps; sites get the `Position` contract. |
| `Services/Google/Places/Place.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Places; sites get `Location`. |
| `Services/Google/Places/PlaceMetadata.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Place. |
| `Services/Google/Places/PlaceRegion.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Places; sites get `Region`. |
| `Services/Google/Places/Bounds.php` | INTERNAL | no (1.x; yes in 3.0) | Value object built by Places/PlaceRegion. |

### PubNub module

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Broadcasters/PubNubBroadcaster.php` | INTERNAL | no (1.x; yes in 3.0) | Plumbing: only built by the `pubnub` driver closure (ServiceProvider.php:639); the driver name is the API, a subclass would never be used. |

### Upgrade tooling (one-off, from 1.1)

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Console/UpgradeCommand.php` | INTERNAL | yes | CLI `folklore:upgrade [--check]` is the API (upgrade.md); class registered only by ServiceProvider.php:437. |
| `Rector/FolkloreSetList.php` | PUBLIC | already final | `FolkloreSetList::UPGRADE_2_0` is what a site puts in its rector.php (upgrade.md "The Rector rules"). |
| `Rector/JsonAttributeNameRector.php` | INTERNAL | already final | Rule of the set list; sites use the set, not the rule. |
| `Rector/MediaResourceSubclassRector.php` | INTERNAL | already final | Rule of the set list. |
| `Rector/MediasRepositoryConstructorRector.php` | INTERNAL | already final | Rule of the set list. |
| `Rector/PanneauContractTypesRector.php` | INTERNAL | already final | Rule of the set list (upgrade.md:75 describes the behaviour, not the class). |
| `Upgrade/Upgrade.php` | INTERNAL | yes | Engine of `folklore:upgrade`; only UpgradeCommand and the checks use it. |
| `Upgrade/UpgradeCheck.php` | INTERNAL | yes | Runs the checks of `--check`; only UpgradeCommand uses it. |
| `Upgrade/UpgradePlan.php` | INTERNAL | already final | Value object of Upgrade. |
| `Upgrade/Site.php` | INTERNAL | yes | The site read as text/config/DB, used by every check. |
| `Upgrade/SourceFile.php` | INTERNAL | already final | Value object of Site. |
| `Upgrade/Occurrence.php` | INTERNAL | already final | Value object of Site. |
| `Upgrade/Finding.php` | INTERNAL | already final | Value object of the checks. |
| `Upgrade/Severity.php` | INTERNAL | n/a (enum) | Enum of Finding. |
| `Upgrade/ConfigChange.php` | INTERNAL | already final | Value object of Upgrade. |
| `Upgrade/ConfigFile.php` | INTERNAL | yes | Editor of config/site.php; used by Upgrade and InstallCommand only. |
| `Upgrade/ModuleUsage.php` | INTERNAL | yes | Detection of 1.1 module usage (must stay, incl. removed modules via RemovedModulesCheck); used by Upgrade, ModulesCheck, PackagesCheck. |
| `Upgrade/IsolatedLoader.php` | INTERNAL | yes | Loads site classes in a child process for Upgrade\Site. |
| `Upgrade/ModelFile.php` | INTERNAL | yes | Source reader for JsonSchemaConverter / JsonDeclarationsCheck. |
| `Upgrade/JsonSchemaConverter.php` | INTERNAL | yes | Converts 1.x declarations for `--check`/upgrade. |
| `Upgrade/JsonSchemaConversion.php` | INTERNAL | already final | Value object of JsonSchemaConverter. |
| `Upgrade/SchemaNode.php` | INTERNAL | already final | Already `@internal`. |
| `Upgrade/BlockOwner.php` | INTERNAL | already final | Blocks conversion plumbing. |
| `Upgrade/BlocksConversion.php` | INTERNAL | already final | Blocks conversion plumbing. |
| `Upgrade/BlocksInventory.php` | INTERNAL | already final | Blocks conversion plumbing. |
| `Upgrade/ModelBlocksConversion.php` | INTERNAL | already final | Blocks conversion plumbing. |
| `Upgrade/SharedBlocks.php` | INTERNAL | yes | Exception thrown and caught inside folklore:upgrade (UpgradeCommand). |
| `Upgrade/MediaPivotRows.php` | INTERNAL | already final | Value object of Upgrade. |
| `Upgrade/Checks/Check.php` | INTERNAL | n/a (interface) | Interface of the checks; only implemented in Upgrade/Checks. |
| `Upgrade/Checks/BlocksCheck.php` | INTERNAL | yes | Check of `--check`. |
| `Upgrade/Checks/DeprecatedApiCheck.php` | INTERNAL | yes | Check of `--check`. |
| `Upgrade/Checks/JsonCodeCheck.php` | INTERNAL | yes | Check of `--check`. |
| `Upgrade/Checks/JsonDeclarationsCheck.php` | INTERNAL | yes | Check of `--check`. |
| `Upgrade/Checks/MediasCheck.php` | INTERNAL | yes, but tests subclass it | Check of `--check`; tests/Feature/Upgrade/UpgradeCheckTest.php:927 extends it anonymously: `final` needs that test changed. |
| `Upgrade/Checks/ModulesCheck.php` | INTERNAL | yes | Check of `--check`. |
| `Upgrade/Checks/PackagesCheck.php` | INTERNAL | yes | Check of `--check`. |
| `Upgrade/Checks/PanneauContractsCheck.php` | INTERNAL | yes | Check of `--check`. |
| `Upgrade/Checks/RemovedModulesCheck.php` | INTERNAL | yes, but tests subclass it | Must keep detecting organisations/sites/pubsubhubbub after their removal; UpgradeCheckTest.php:139,197 extend it to override `hasPanneau5()`: `final` needs those tests changed. |
| `Upgrade/Checks/StoredReferencesCheck.php` | INTERNAL | yes | Check of `--check`. |

### Removed modules still shipping (decisions/0012)

| Class (`src/Folklore/…`) | Proposed | final? | Reason |
|---|---|---|---|
| `Contracts/Repositories/Organisations.php` | REMOVE | n/a | Organisations module; bound by ServiceProvider.php:267-272. |
| `Contracts/Entities/Organisation.php` | REMOVE | n/a | Organisations module. |
| `Contracts/Entities/OrganisationInvitation.php` | REMOVE | n/a | Organisations module. |
| `Contracts/Entities/OrganisationMember.php` | REMOVE | n/a | Organisations module. |
| `Entities/Organisation.php` | REMOVE | n/a | Organisations module. |
| `Entities/OrganisationInvitation.php` | REMOVE | n/a | Organisations module. |
| `Entities/OrganisationMember.php` | REMOVE | n/a | Organisations module. |
| `Models/Organisation.php` | REMOVE | n/a | Organisations module. |
| `Models/OrganisationInvitation.php` | REMOVE | n/a | Organisations module. |
| `Models/OrganisationMember.php` | REMOVE | n/a | Organisations module. |
| `Repositories/Organisations.php` | REMOVE | n/a | Organisations module (ServiceProvider.php:47 import). |
| `Contracts/Site/Factory.php` | REMOVE | n/a | Site manager; bound by ServiceProvider.php:336-343. |
| `Contracts/Site/Site.php` | REMOVE | n/a | Site manager. |
| `Site/Manager.php` | REMOVE | n/a | Site manager (ServiceProvider.php:56 import). |
| `Site/Site.php` | REMOVE | n/a | Site manager. |

## Method level

Rule used: on the public base classes, the 1.x protected methods stay public API (decisions/0003: sites override them untyped); the protected methods added in 2.0 are extension points only when a doc, a stub or a subclass in `src` overrides them, otherwise they get `@internal` on the method. Methods that override a parent of another package (Panneau's `Repeater`, `Relation`, `Slug`, `MediathequeResource`; Laravel's) follow that parent's contract and are not listed.

### `Repositories\Entities` (Entities.php)

| Method / property | Decision | Evidence |
|---|---|---|
| `newModel()` (abstract), `newQuery()`, `getDefaultParams()`, `getQueryParams()`, `buildQueryFromParams()`, `orderQuery()`, `getOrderableColumns()`, `getQueryFromIdentifier()`, `getFromQuery()`, `saveData()`, `fillModel()`, `fillModelJsonAttributes()`, `syncRelations()` | Extension points | current-state.md:68-78 (what 1.1 sites override); stubs override `newModel()` |
| `findModelById()`, `newQueryWithParams()`, `isOrderableColumn()`, `getUnorderableColumns()`, `whereLikeLiteral()`, `getJsonAttributeFillable()`, `getJsonAttributeExclude()` | Public (1.x protected, kept by decisions/0003) | Existed in v1.1; tests override `getUnorderableColumns()` (EntitiesOrderTest) |
| `getJsonAttributeName()` | Public, should get `@deprecated` with `$jsonAttributeName` | Only the property is `@deprecated` (Entities.php:53) |
| `searchKeys()` | Extension point (2.0) | architecture.md:120, CHANGELOG alpha.19 ("A repository can override `searchKeys()`") |
| `getOrderColumns()` | Extension point (2.0) | `$orderColumns` docblock points to it (Entities.php:100-108); `Repositories\Pages` overrides it (Pages.php:150) |
| `getEntityFromModel()`, `getEntitiesFromModels()`, `getIdFromItem()`, `getIdsFromItems()`, `setGlobalQuery()` (public) | Public (1.x) | v1.1 |
| Properties `$globalQuery`, `$jsonAttributeName` (deprecated), `$jsonAttributes`, `$loadsJsonReferences`, `$jsonReferencesDepth`, `$jsonAttributeFillable`, `$jsonAttributeExclude`, `$queryColumns`, `$orderableColumns`, `$orderColumns`, `$identifierHandleColumn`, `$searchesWithScout`, `$searchKeysLimit` | Extension points | current-state.md:79, architecture.md:120-122, json-data.md, CHANGELOG [Unreleased] (`$jsonAttributeFillable = '*'`) |
| `getSearchKeyName()`, `orderBySearchKeys()`, `newQueryInContext()`, `newQueryFromParams()`, `getContextParams()`, `saveDataInTransaction()`, `hasJsonDataSchema()`, `fillJsonDataSchemas()`, `caseInsensitiveLikeOperator()`, `getJsonAttributes()`, `getMergedJsonAttributes()`, `mergeJsonAttributes()` | `@internal` on the method | New in 2.0; no override in src, stubs or docs. `getEntityKeyName()` and `getParamsFromQuery()` stay public: machine calls them. `getContextParams()` is called by `ChecksSlugs::getSlugContextParams()` (a package trait, fine for `@internal`) |

### `Repositories\Pages`, `Users`, `Medias`

| Class | Extension points | `@internal` |
|---|---|---|
| `Pages` | `newModel()`, `buildQueryFromParams()`, `getOrderColumns()`, `prepareDuplicate()` (decisions/0027, overridden here), `getSlugContextParams()` (ChecksSlugs hook, overridden here), `$queryColumns` | `dataColumn()` (returns the internal `JsonPath`), `locales()`. Note: 1.1's `Pages` had protected `newQuery()`, `saveData()` and `saveBlocksAndData()`, gone in 2.0 (blocks in JSON): a site subclass overriding them now overrides the base's `newQuery()`/`saveData()` instead; worth a line in upgrade.md if not there |
| `Users` | `newModel()`, `fillModel()` (1.x) | `findModelByAuthIdentifier()`, `whileRetrievingAuthUser()` (new, auth-provider plumbing for decisions/0017). `$userProvider` is 1.x |
| `Medias` | `newModel()`, `newQuery()`, `buildQueryFromParams()`, the 1.x download hooks `downloadFile()`, `checkDownloadContentLength()`, `isAllowedDownloadUrl()`, `getDownloadHost()`, `getDownloadAllowedHosts()`, `getDownloadMaxSize()`, `newHttpClient()`, `getDownloadDirectory()`, `getNameFromPath()`, properties `$downloadConnectTimeout`, `$downloadTimeout`, `$downloadMaxSize` (config/site.php documents `$downloadMaxSize`) | none: all protected methods existed in 1.1 |

### Repository traits (Q2: public, helpers `@internal`)

| Trait | Extension points | `@internal` |
|---|---|---|
| `Concerns\ChecksSlugs` | `slugExists()` (contract), `getSlugColumn()`, `newSlugQuery()` (architecture.md:224), `getSlugContextParams()` (overridden by Pages) | none |
| `Concerns\DuplicatesEntities` | `duplicateEntity()`, `checkDuplicatedRelations()` (contract), `prepareDuplicate()` (docblock: "override it", decisions/0027) | `replicateForDuplicate()`, `copyDuplicatedRelations()` |
| `Concerns\GivesBlockIds` | `saveData()` (the 1.x hook it overrides), `withBlockIds()` (urbania.media calls it) | `blockPaths()` |

### Entities and models

| Class | Extension points | `@internal` |
|---|---|---|
| `Entities\ModelEntity` | constructor, `id()`, `getModel()`, protected readonly `$model` | none |
| `Entities\Block` | `blockSchema(BlockLevel)` (static, the contract), constructor, `data()`, `blocks()`, protected `$data` | none |
| `Entities\Media` | protected `$model`, `$files`, `$metadata`, `$thumbnailUrl`, `getOriginalFile()` (all 1.x) | `getMainFile()` (new in 2.0) |
| `Entities\Image` | protected `$sizes`, `$filters` (1.x) | `setFilters()` already `@deprecated`; `pendingImage()` (public, new): `@internal` |
| `Entities\ImageSize` | constructor, protected `$image`, `$size`, `$filters`, `$format` (1.x) | `variant()`, `legacyUrl()`, `legacyFormat()`, `legacySize()`, `legacyDimension()`, `legacyNumber()`, `$variant`, `$resolved`, `$legacy*` (all new in 2.0). 1.1's protected `getDimension()` is gone |
| `Entities\User` | protected `$model`, `syncTwoFactorAttributes()` (1.x) | none |
| `Entities\Blocks\*` | `blockSchema()`, and `blockLabel()`, `blockIcon()`, `blockFields()` of `DeclaresBlockFields` | `ReadsBlockData`'s helpers, see Q4 |
| `Models\Page` | `jsonDataSchema()` (docblock: a site model adds its properties with `parent::jsonDataSchema()`), `toEntity()`, `sluggable()`, `$entitiesByType`, `pageModel()` | `media()` (protected static, new) |

### Panneau

| Class | Extension points | `@internal` |
|---|---|---|
| `Resources\Pages` | `fields()`, `layout()`, `list()`, `updating()`, `titleField()`, `slugField()`, `descriptionField()`, `parentField()`, `blocksField()`, `publishedField()`, `publicationFields()` (architecture.md:340-343) | `urlField()` (Q10), `withOtherLocales()` |
| `Resources\Users` | `fields()`, `list()`, `nameField()`, `emailField()`, `passwordField()`, `roleField()` (architecture.md:343) | `usersTable()` |
| `Resources\Medias` | `mediaTypes()` (architecture.md:342), `fields()`, `list()`; `file()` overrides MediathequeResource | none |
| `Resources\Concerns\EditsFields` | `insertAfter()`, `insertBefore()`, `replaceField()`, `withoutFields()`, `localized()` (architecture.md:343) | `adminLocales()`, `trans()` |
| `Fields\Blocks` | `types()`, `onlyTypes()`, `exceptTypes()`, `maxDepth()`, `blockTypes()` (architecture.md:299-309 overrides it and reads Panneau's `$types` cache), `fieldsOfBlock()` (Panneau's `ItemSerializer` reads it; `preload()` is removed, [#218](https://github.com/folkloreinc/laravel-folklore/issues/218)), `blocksOf()` (urbania.media and a client site override it), `level()`, `depthLimit()`, `DEFAULT_MAX_DEPTH` | `nestedIn()`, the protected properties `$givenTypes`, `$onlyTypes`, `$exceptTypes`, `$maxDepth`, `$level`, `$parentField`. |
| `Fields\PageSlug` | `notUnique()` (moves to Panneau's `Slug`, see [Coordinated with laravel-panneau](#coordinated-with-laravel-panneau)), `parentField()`, `url()` (Panneau's), `$parentField` | `pageUrl()`, `isHome()`, `findPage()` (Q10: `url()` is the documented way) |
| `Fields\Role` | constructor | `roles()`, `rolesModule()` (protected static) |
| `EntitiesRepository`, `SearchableEntitiesRepository` | the classes stay public and extensible (Q3, corrected): `RESERVED_PARAMS`, the constructor, the methods of Panneau's repository contracts, and the protected extension points `scoped()`, `toEntitiesQuery()`, `filters()`, `valuesForCreate()`, `connection()`; their behaviour is documented (architecture.md, "Repository adapter") | none |
| `BlockTypes` | `register()`, `all()`, `ids()`, `flush()` | `declared()`, `$registered` |
| `Roles\UserRoleStore` | the `RoleStore` methods, `NO_ROLE` | `modelOf()` |

### Pages helpers that are public types (Q1: public and `final`, plumbing `@internal`)

| Class | Public | `@internal` on the method |
|---|---|---|
| `Pages\BlocksType` | `onlyTypes()`, `exceptTypes()`, `depth()`, the `ListType` API | constructor, `withIds()`, `withNewIds()`, `getDepth()`, `getLevel()`, `getDeepest()`, `getTypes()`, `getOnlyTypes()`, `getExceptTypes()`, `getOf()` (read by Panneau's field, the registry and Upgrade) |
| `Pages\BlockLevel` | `blocks()`, readonly `$level`, `$depth` | constructor, `exceeded()` |
| `Pages\BlockRegistry` | `toEntity()`, `toEntities()`, `listSchema()`, `types()`, `depth()`, `CONFIG`, `DEPTH` | `withIds()`, `union()` (which upgrade.md replaces with `Json::blocks()`), `configKey()`, `DEPRECATED_CONFIG`, `COMMON_PROPERTIES`, constructor |

### `ServiceProvider`

Public, and the class `final` (Q9): `MODULES`, `MAKE_STUBS`, `moduleEnabled()`. `@internal`: `register()`/`boot()` are Laravel's; the public `bootMail()`, `bootHttp()`, `bootAuth()`, `bootPubNubBroadcaster()`, `bootLocal()` and every protected `register*()`/`boot*()`/`checkModuleRequirements()`. Also: the docblock of `MODULES` (ServiceProvider.php:84-90) sits above `MAKE_STUBS`, so `MAKE_STUBS` has two docblocks and `MODULES` none.

## Removed modules: what still ships

Line numbers are at `v2.x` `2220382`; the lines that #211 cites (`ServiceProvider.php:124-133` and `:155-165`, at `946c19b`) have moved.

### Organisations (decisions/0012: removed "with the unused `roles` table")

- Classes (11): `src/Folklore/Contracts/Repositories/Organisations.php`, `src/Folklore/Contracts/Entities/Organisation.php`, `OrganisationInvitation.php`, `OrganisationMember.php`, `src/Folklore/Entities/Organisation.php`, `OrganisationInvitation.php`, `OrganisationMember.php`, `src/Folklore/Models/Organisation.php`, `OrganisationInvitation.php`, `OrganisationMember.php`, `src/Folklore/Repositories/Organisations.php`.
- `src/Folklore/ServiceProvider.php:47` (`use Folklore\Repositories\Organisations`), `:122` (`'organisations' => []` in `MODULES`), `:267-272` (binding of the contract).
- `config/site.php:172-173` (comment and `'organisations' => false`); `docs/architecture.md:52`.
- Migrations: `src/migrations/2023_03_15_000000_create_organisations_table.php`, `2023_03_15_000001_create_organisations_members_table.php`, `2023_03_15_000003_create_organisations_invitations_table.php`, and `2023_03_15_000002_create_roles_table.php`. They are published with the others by `bootLocal()` (ServiceProvider.php:654-659); nothing loads them otherwise.
- `roles` table vs `role` column: nothing in `src` reads the `roles` table (no model, no query; current-state.md:119 "a `roles` table with no model"). The Panneau roles use the `role` **column** of `users`: `2020_01_01_000000_add_role_to_users.php` (default `guest`), read by `Panneau\Roles\UserRoleStore` (`NO_ROLE = 'guest'`), written by `Repositories\Users::fillModel()` (Users.php:61-65) and `users:create --role`; tests run it (StandardResourcesTestCase.php:69, UsersRoleTest.php:21, UsersCreateCommandTest.php:23). So: remove `create_roles_table`, keep `add_role_to_users`. Note that `add_role_to_users` is the only migration still written as a named class (`class AddRoleToUsers`), not `return new class`.
- Tests: `tests/Feature/Migrations/OrganisationsMigrationsTest.php` (also covers `roles`), `tests/Feature/Repositories/OrganisationsRepositoryTest.php`, `tests/Feature/Modules/ModulesOnTest.php:7,62`, `tests/Feature/Modules/ModulesOffTest.php:7,79`.
- `phpstan-baseline.neon`: 74 entries on the 9 organisation files that have some (Entities 16+16+10, Repository 16, Models 4+3+4, Contracts 2+3); regenerate the baseline.
- `CHANGELOG.md` [Unreleased] "Fixed" (line 30) names "the organisations' entities": reword when the module is removed in the same release.
- No lang file, no stub, no `ModuleUsage` entry. Detection stays in `Upgrade\Checks\RemovedModulesCheck::MODULES` (:26) and `::REMOVED['Organisations']`.
- Other code that only exists for them: `Contracts\Repositories\Organisations` imports `Contracts\Entities\User`; `Entities\Concerns\IdentifiedByEntityKey` is used by the 3 organisation entities (stays for the others).

### Site manager (`sites`)

- Classes (4): `src/Folklore/Site/Manager.php`, `src/Folklore/Site/Site.php`, `src/Folklore/Contracts/Site/Factory.php`, `src/Folklore/Contracts/Site/Site.php`.
- `src/Folklore/ServiceProvider.php:56` (import), `:123` (`MODULES`), `:152-154` (`registerSite()` call), `:336-343` (`registerSite()`).
- `config/site.php:175-176`; `docs/architecture.md:53`. The manager reads `site.sites` and `site.default` (Manager.php:61, :84), which `config/site.php` doesn't declare.
- Tests: `tests/Feature/Site/SiteManagerTest.php`, `tests/Unit/Site/SiteTest.php`, `ModulesOnTest.php:11,69,99`, `ModulesOffTest.php:11,110`. Keep `tests/fixture/upgrade-site/app/Providers/AppServiceProvider.php:6` (fixture of the detection).
- `phpstan-baseline.neon`: 30 entries (Manager 19, Site 10, Factory 1).
- Detection stays in `RemovedModulesCheck::REMOVED['The site manager']`.

### PubSubHubbub (removed by #234, CHANGELOG [Unreleased])

Confirmed gone: no class under `src/Folklore/Services/PubSubHubbub`, `Contracts/Services/PubSubHubbub` or `Console/PubSubHubbub*`; no key in `ServiceProvider::MODULES` or `config/site.php`; no migration, lang file, stub or baseline entry. What remains is intended: `Upgrade/Checks/RemovedModulesCheck.php:26` (`MODULES`), `REMOVED['PubSubHubbub']` and `:94` (info when a `pubsubhubbub` config is set), and `tests/Feature/Modules/RemovedPubSubHubbubTest.php`. Suggestion: generalize that test's `test_the_classes_reported_as_removed_dont_ship()` and `test_the_module_is_not_a_module_of_the_package()` to the three modules once organisations and sites go.

### `Contact`, `Person`, `Contactable`

- decisions/0012 says removed ("which nothing implements"); upgrade.md:31, RemovedModulesCheck.php:12-14 and CHANGELOG alpha.19 say kept "because the `customerio` module reads `Contact`".
- The code: `Contracts\Services\CustomerIo\Customer extends Contact` (Customer.php:10), and `Contact extends HasLocalePreference, Person` (Contact.php:7); `Services\CustomerIo\Client` tests `instanceof Contact` and calls `email()`, `phone()`, `name()`, `firstName()`, `lastName()`, `birthdate()` (Client.php:55, 66, 380-388, 450). So `Contact` and `Person` are load-bearing. `Contactable` (`toContact()`) is referenced by nothing in `src` or `tests` except the upgrade test and fixture that check it is *not* reported.
- Decided (Q11): `Contact` and `Person` stay (decisions/0012 is amended), `Contactable` is removed and reported by `folklore:upgrade --check`.

## Decided

Decided on 2026-12-02. Each Q*n* answers the question of the proposal with the same number; the tables above follow them.

- **The rule.** Public only when the docs or a stub tell a site to use it, or a site uses it; everything else `@internal`. What decisions/0012 removes is removed in 2.0, not deprecated. Applying it to the rows that no question covered moved 6 classes from PUBLIC to INTERNAL (their reason starts with "Guiding rule"): `Composers\Concerns\ComposesRoutes`, the bound implementations `Services\CustomerIo\Client` and `Services\Google\Drive`, `Maps` and `Places` (sites use their contracts), and `Support\Csv`.
- **Q1.** `Pages\BlocksType` and `Pages\BlockLevel` are public and `final`; their constructors and plumbing methods are `@internal`. `Pages\BlockPaths` is public and `final`, with `of()` and `map()` only (see below).
- **Q2.** `Repositories\Concerns\ChecksSlugs`, `DuplicatesEntities` and `GivesBlockIds` are public; their helper methods are `@internal`.
- **Q3 (corrected after the review against the projects on 2.x).** `Panneau\EntitiesRepository` and `SearchableEntitiesRepository` stay public and extensible, as on `v2.x`: machine extends both (for aggregates, calling `scoped()` and `toEntitiesQuery()`), and urbania.media extends `EntitiesRepository`.
- **Q4.** `Entities\Blocks\Concerns\ReadsBlockData` stays `@internal`; a site's block types read `data()`.
- **Q5.** `Support\OtherLocales` is public and `final`, with `keep()` only.
- **Q6.** `Repositories\Query\JsonPath` is `@internal`.
- **Q7 (corrected).** `Eloquent\MediaReferences` stays extensible: urbania.ca extends it. The first answer said nothing extends it; the first search missed the projects whose `composer.json` is in a subfolder.
- **Q8.** `Support` stays public where sites use it. `RegistersBindings` stays public (a project on 2.x uses it); `AttachToMacroable` is `@internal`; `SyncRelations` is `@deprecated`, removed in 3.0; the dead `array_is_list()` polyfill of `helpers.php` is removed.
- **Q9.** `ServiceProvider` keeps its public name and becomes `final`; its `boot*()` and `register*()` methods are `@internal`. Public: `MODULES`, `MAKE_STUBS`, `moduleEnabled()`.
- **Q10.** `PageSlug::pageUrl()`, `isHome()`, `findPage()` and `Resources\Pages::urlField()` are `@internal`; `url()` is the documented way.
- **Q11, Q12.** `Contracts\Entities\Contactable` and `Contracts\Services\Google\Places\LocationType` are removed before the release candidate, and `folklore:upgrade --check` reports a site that implements either. `Contact` and `Person` stay: decisions/0012 is amended.
- **Q13.** The 1.x value objects and plumbing classes are `@internal` now, `final` in 3.0, except `Services\CustomerIo\CustomerObject`, which a client site builds (see below).
- **Q14.** The tests stop subclassing `Upgrade\Checks\RemovedModulesCheck` and `MediasCheck` (`tests/Feature/Upgrade/UpgradeCheckTest.php`), so that they can be `final`.
- **Q15.** An allow-list test of the public classes (the PUBLIC and DEPRECATED-1.x rows) fails when a class outside it lacks `@internal`. It is also the list for `docs/architecture.md`.
- **Removals.** The 17 REMOVE files go as listed: organisations (11), the site manager (4), `Contactable` and `LocationType`, with the organisations' migrations and the `roles` table's ([Removed modules](#removed-modules-what-still-ships)). The DEPRECATED-1.x rows stay until 3.0, each with its `@deprecated` tag.
- **Methods.** As proposed in [Method level](#method-level), with every open choice resolved to `@internal`: `Entities\Image::pendingImage()`, `Models\Page::media()`, `Panneau\Roles\UserRoleStore::modelOf()`, `Pages\BlockRegistry::union()` and `withIds()`.

### Conflicts with the code, resolved

Uses found in the sites of the Folklore workspace (2026-12-02) that the first decisions would have broken, and how they are resolved:

- **Q1, `Pages\BlockPaths`.** urbania.media calls `BlockPaths::of()` and `map()`, in a Panneau adapter and in a trait of its repositories that saves nested blocks. Under the rule, a class a site uses is public: `BlockPaths` is public and `final`, with `of()` and `map()` only; its other methods are `@internal`.
- **Q13, `Services\CustomerIo\CustomerObject`.** A client site builds it (`new CustomerObject([...])`) to export objects to Customer.io: it is public. The other value objects of the 1.x services stay `@internal`.
- **Q3, the Panneau adapters.** urbania.media subclasses `Panneau\EntitiesRepository` to add the duplication, and machine subclasses both adapters to add aggregates. Both adapters stay public and extensible; a site may move its duplication to the repository's `DuplicatesEntities` trait (decisions/0027) when it wants, but nothing forces it.
- **Review against the projects on 2.x.** Classes and methods that the projects running 2.x extend or call stay public: `Eloquent\MediaReferences` (urbania.ca), the five metadata entities, `Http\Resources\PaginationResource` and `Support\Concerns\RegistersBindings` (urbania.ca), `Services\CustomerIo\Customer` (two projects), `Fields\Blocks::blocksOf()` (urbania.media, a client site), `GivesBlockIds::withBlockIds()` (urbania.media), `Repositories\Entities::getEntityKeyName()` and `getParamsFromQuery()` (machine).
- **Upgrade tooling.** urbania.media's own one-off command calls `Upgrade\Upgrade::decodeJson()`. `@internal` stands; the site copies the helper.

### Coordinated with laravel-panneau

Decided in laravel-panneau, with changes here:

- The protected properties of Panneau's fields become `@internal`: `Panneau\Fields\Page`, `Pages` and `PageSlug` call setters instead; `Slug::notUnique()` moves to Panneau; a protected `readValue()` replaces the reads of `$resolveUsing`.
- `Panneau\Resources\Pages` stops overriding Panneau's internal `allFields()`, and `Panneau\Fields\BlockLookups`, which called `repositoryScope()`, is removed ([#218](https://github.com/folkloreinc/laravel-folklore/issues/218)).
