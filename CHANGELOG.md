# Changelog

All notable changes to `folklore/laravel-folklore` 2.x are documented in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

2.0 is in development on the `v2.x` branch ([#56](https://github.com/folkloreinc/laravel-folklore/issues/56), [roadmap](docs/roadmap.md)). It is released in slices, tagged `v2.0.0-alpha.N`, then `beta.N` and `rc.N`. Until the release candidate, an alpha can break the previous one: each alpha lists its breaking changes since the previous one under **Breaking changes**.

1.x is released from the [`v1.1`](https://github.com/folkloreinc/laravel-folklore/tree/v1.1) branch; its changes are in its [GitHub releases](https://github.com/folkloreinc/laravel-folklore/releases).

## [Unreleased]

## [2.0.0-alpha.24] - 2026-12-18

The legacy mode of image URLs becomes a step of the upgrade, with `folklore:upgrade --check` reporting it and a recipe to move to presets; in that mode, the admin has no image editor. Every resource's image fields get the transform saved for their use back in the editor, without site code. The lowest accepted Guzzle is a release without the advisory of 2026-12-17.

### Breaking changes

- The `panneau` module needs `folklore/laravel-panneau` 5.0.0-alpha.49 or later, for its `MediaValueReader`: `composer.json` conflicts with the pre-releases below it, and CI runs the tests on it. The media of blocks keep their transform in the admin through it, instead of a conversion of the plugin. Run `composer require folklore/laravel-panneau:^5.0.0-alpha.49`.

### Added

- The Panneau plugin gives the transform saved for a use back to the image editor for the image fields of every resource, not only for blocks, without site code: it decorates laravel-panneau's `MediaValueReader` ([laravel-panneau#465](https://github.com/folkloreinc/laravel-panneau/pull/465)), so that a `toItem()` or a field's `resolveUsing()` can give an `Image` entity with its transform, another entity with a model, or the value of `Json::media(transform: true)` (`{ "id": <media>, "transform" }`), at every level. The field drops the transform when it keeps none.
- In the legacy mode of image URLs, the admin has no image editor: the panneau module sets `panneau.media.transforms` to false, which laravel-panneau reads from [#463](https://github.com/folkloreinc/laravel-panneau/pull/463) on. The media and image fields have no editor and no crop step, their `crop()` and `ratios()` are ignored, and a transform saved before is dropped on the next save. A field that calls `transforms(true)` keeps its editor.

### Changed

- **Security:** the lowest accepted Guzzle is 7.19.1 or 8.8.1 (`^7.19.1|^8.8.1`, was `^7.17.4|^8.6.4`). The releases below are affected by PKSA-m2sm-vwsc-j9wy (a `Proxy` request header used as the HTTP proxy on CLI application servers), published on 2026-12-17, and Composer no longer installs them. A site on an older Guzzle updates it with `composer update guzzlehttp/guzzle`.
- `Page::image()` reads the value with `Image::fromValue()`, so a page model whose `image` is `Json::media(transform: true)` gives its image with the edits of the use.
- `site.medias.image_urls` set to `legacy` is a step of the upgrade, not a final state ([decisions/0029](docs/decisions/0029-legacy-image-urls-are-a-step-of-the-upgrade.md)): its 1.x URLs can't crop, so the crop, rotation, flips and focal point of Panneau's image editor are ignored. `folklore:upgrade --check` reports a site in the legacy mode as to do, after the upgrade too, with what is left to move to presets: the legacy image routes without `Route::image()`, a 1.x route named `image`, the sizes of `image.sizes` without a preset, the `Json::media()` without `transform: true` (but those of keys that name other media: `video`, `files`…), and the `new Image()` of `Folklore\Entities\Image` (grouped `use` statements included). A site upgraded in the legacy mode now gets that finding, and `--check` exits with an error, until it moves. `folklore:upgrade` still sets `legacy` for a site with no `Route::image()`. The upgrade guide has a recipe, [Moving to presets](docs/upgrade.md#moving-to-presets).

## [2.0.0-alpha.23] - 2026-12-15

Faster Panneau lists: a list resolves the references in the JSON attributes of its page together. The lowest accepted Guzzle is now a release without a security advisory. No breaking change since alpha.22.

### Changed

- **Security:** the lowest accepted Guzzle is 7.17.4 or 8.6.4 (`^7.17.4|^8.6.4`, was `^7.15.2|^8.0.1`). The releases below are affected by security advisories published since November 2026, such as proxy credentials disclosed to tunneled origins and response header lines misread as separate headers, and Composer no longer installs them. A site on an older Guzzle updates it with `composer update guzzlehttp/guzzle`.
- A Panneau list resolves the references in the JSON attributes of its page together (`withJsonReferences()`), with one query per key for the page. An entity that reads its data when it is built, such as its media, no longer runs its own queries: a list of 20 films and the people it names went from 243 queries to 54 on a site.

## [2.0.0-alpha.22] - 2026-12-05

The users of the `repository` provider in a Panneau admin: with `folklore/laravel-panneau` 5.0.0-alpha.40, the `panneau` module gives Panneau a `UserStore` and Fortify actions for them, so `panneau:user`, the password reset, the account page and the invitations work without a class of the site. Run `composer require folklore/laravel-panneau:^5.0.0-alpha.40` to use them; the module still works from 5.0.0-alpha.37. No breaking change since alpha.21.

### Added

- The users of the `repository` provider in Panneau's `panneau` auth mode, with `folklore/laravel-panneau` 5.0.0-alpha.40 or later: the panneau module gives Panneau a `UserStore` (`Panneau\Auth\UserStore`) and the Fortify actions that save through the users repository (`Panneau\Auth\CreateNewUser`, `ResetUserPassword`, `UpdateUserProfileInformation`, `UpdateUserPassword`), with the rules of Panneau's defaults. When the guard of `panneau.auth.guard` uses the `repository` driver, it sets them in `panneau.auth` for the keys a site left to Panneau's defaults, so the login, the password reset, the account page, the invitations and `php artisan panneau:user` work without code of the site. A site's own classes win. With an earlier laravel-panneau, nothing changes ([#265](https://github.com/folkloreinc/laravel-folklore/issues/265)).

### Changed

- `folklore:upgrade --check` reads the declared reference paths with their conditions, the `patterns` of laravel-json-data's `JsonData::referencePaths()`: `blocks.*.image` when `['at' => 'blocks.*', 'key' => 'type', 'in' => ['text']]` applies to the objects of a union's `text` variant only. A string at the same key of another variant, such as a stack block's `image`, is reported among the strings at paths the cast doesn't declare, instead of as a declared reference ([#246](https://github.com/folkloreinc/laravel-folklore/issues/246)).
- `SeedsData::replaceDataAtPaths()` matches paths with laravel-json-data's `PathPattern::matching()` instead of the deprecated `Support\Data`, and keeps integer keys. Nothing in the package uses `Support\Data` anymore ([#220](https://github.com/folkloreinc/laravel-folklore/issues/220)).

### Fixed

- Emptying the role of a user in the admin no longer answers `500`: the users repository stores an empty role (`null` or `''`, as a form sends an emptied field) as `Folklore\Models\User::NO_ROLE` (`guest`), the default of the `role` column, which is not nullable. `UserRoleStore` already reads it as a user without a role. It was the only way to take an access away in an admin whose config defines one role ([#264](https://github.com/folkloreinc/laravel-folklore/issues/264)).

## [2.0.0-alpha.21] - 2026-12-04

On `folklore/laravel-json-data` 1.0.0-alpha.12, whose sync plans are objects, and through its public API instead of the members it made `@internal`; the `panneau` module on `folklore/laravel-panneau` 5.0.0-alpha.37; `Support\Data` deprecated, and media references in JSON data kept in the medias module (decision 0028). Run `composer require folklore/laravel-json-data:^1.0.0-alpha.12`, and `composer require folklore/laravel-panneau:^5.0.0-alpha.37` with the `panneau` module. Breaking changes since alpha.20 are listed first.

### Breaking changes

- The package requires `folklore/laravel-json-data` 1.0.0-alpha.12 or later (`^1.0.0-alpha.12`), whose `JsonDataCast::syncRelations()` returns a `SyncPlan` by relation. A site requires it too: run `composer require folklore/laravel-json-data:^1.0.0-alpha.12`, and read [its changelog](https://github.com/folkloreinc/laravel-json-data/blob/v1.x/CHANGELOG.md) for its own breaking changes: a model assigned at a path that declares no reference, or a reference under a key with a dot or a star, now throws `InvalidJsonData`, and a site's code that reads a sync plan as an array reads `$plan->ids`, `$plan->changed` and `$plan->sync`.
- The `panneau` module needs `folklore/laravel-panneau` 5.0.0-alpha.37 or later: `composer.json` conflicts with the pre-releases below it, and CI runs the tests on it. Panneau's alpha.37 adds the `beforeOrEqual()` and `afterOrEqual()` date rules, and checks a partial update against the stored value of the field a rule names; nothing else changes for a site. Run `composer require folklore/laravel-panneau:^5.0.0-alpha.37`.

### Changed

- The package uses the public API of `laravel-json-data` 1.0.0-alpha.12 instead of members it made `@internal`: `JsonData::withUnresolvedReferences()` for partial updates of JSON attributes in the repositories, and `PathPattern::matching()` in `folklore:upgrade --check`'s stored references check. `folklore:upgrade` reads the sync plans of alpha.12 as objects.

### Deprecated

- `Support\Data` is deprecated, and removed in 3.0: it is a 1.x copy of the path matcher of `folklore/laravel-json-data`, without the conditions of its path patterns, and its `dot()` renumbers integer keys ([#220](https://github.com/folkloreinc/laravel-folklore/issues/220)). `SeedsData::replaceDataAtPaths()` stays. Media references in JSON data (`MediaReferences`, `MediaUsagesSync`, `Json::media()`) stay in the medias module ([decision 0028](docs/decisions/0028-media-references-stay-in-the-medias-module.md)).

## [2.0.0-alpha.20] - 2026-12-02

The public API of 2.0 marked, with the classes outside it made `final`; the `organisations`, `sites` and `pubsubhubbub` modules removed; `Blocks` built on the single traversal of nested fields of `folklore/laravel-panneau` 5.0.0-alpha.36, which serializes the relations, media and links inside blocks as references; the pages repository filling a page from its model's schema; downloads of medias from a URL limited to allowed hosts; `folklore:upgrade --data-only`, and fixes to `folklore:upgrade`. The `panneau` module needs `folklore/laravel-panneau` 5.0.0-alpha.36 or later: run `composer require folklore/laravel-panneau:^5.0.0-alpha.36`. Breaking changes since alpha.19 are listed first.

### Breaking changes

- The public API is marked ([#211](https://github.com/folkloreinc/laravel-folklore/issues/211)): see **Changed**. These classes are now `final`, and a subclass of them fails to load: `ServiceProvider`, `Exceptions\ModuleRequirementMissing`, `Pages\BlockRegistry`, `Pages\BlocksType`, `Pages\PageRoutes`, `Pages\InvalidBlockSchema`, `Panneau\BlockTypes`, `Panneau\Fields\Pages`, the console commands (`daemon:restart`, `folklore:install`, `folklore:upgrade`, `users:create`, `assets:view` and the `make:*` commands; their names and options are the API), and the internal classes of the upgrade tooling and of the modules' plumbing (`Pages\PagesModelsDiscovery`, `Panneau\PanneauServiceProvider`).
- The `array_is_list()` polyfill of `Support/helpers.php` is removed: PHP 8.1 and later have the function, and the package requires PHP 8.3 ([#211](https://github.com/folkloreinc/laravel-folklore/issues/211)).
- Medias are downloaded from a URL only from the hosts of `site.medias.download.allowed_hosts`, which lists none by default: see **Changed**.
- The `organisations` and `sites` modules are removed, as [decisions/0012](docs/decisions/0012-other-modules.md) settled and `folklore:upgrade --check` already reported ([#211](https://github.com/folkloreinc/laravel-folklore/issues/211)): the organisations' repository, models, entities and contracts (`Repositories\Organisations`, `Models\Organisation*`, `Entities\Organisation*`, `Contracts\Repositories\Organisations`, `Contracts\Entities\Organisation*`), their migrations and the unused `roles` table's (`2023_03_15_000000` to `000003`), the site manager (`Site\*`, `Contracts\Site\*`), and the `site.modules.organisations` and `site.modules.sites` switches. A site that turns them on gets nothing registered, and `folklore:upgrade --check` keeps reporting them: move the code into the application, or keep the site on 1.1. The `add_role_to_users` migration stays: the Panneau roles and `users:create` use the `role` column.
- The `Contracts\Entities\Contactable` and `Contracts\Services\Google\Places\LocationType` interfaces are removed: nothing in the package implements or reads them ([#211](https://github.com/folkloreinc/laravel-folklore/issues/211)). `folklore:upgrade --check` reports a site's classes that name them, as breaking. `Contact` and `Person` stay, for the `customerio` module.
- The `pubsubhubbub` module is removed, as [decisions/0012](docs/decisions/0012-other-modules.md) settled and `folklore:upgrade --check` already reported: `Services\PubSubHubbub\*`, `Contracts\Services\PubSubHubbub\*`, the `pubsubhubbub:subscribe` and `pubsubhubbub:unsubscribe` commands and the `site.modules.pubsubhubbub` switch. A site that turns it on gets nothing registered, and `folklore:upgrade --check` keeps reporting it: move the code into the application, or keep the site on 1.1 ([#221](https://github.com/folkloreinc/laravel-folklore/issues/221)).
- The `panneau` module needs `folklore/laravel-panneau` 5.0.0-alpha.36 or later: `composer.json` conflicts with the pre-releases below it, instead of below alpha.16 ([#214](https://github.com/folkloreinc/laravel-folklore/issues/214), [#218](https://github.com/folkloreinc/laravel-folklore/issues/218), [#251](https://github.com/folkloreinc/laravel-folklore/pull/251)). From alpha.16 to alpha.26, the module failed with an interface not found when the adapter loaded, below alpha.31 Panneau moved a block whose repeater starts with a media after the others on save, below alpha.35 its `ItemSerializer` doesn't turn the relations and media inside blocks into references, which `Blocks` no longer does, and below alpha.36 it has no single traversal of nested fields, on which `Blocks` is built. Run `composer require folklore/laravel-panneau:^5.0.0-alpha.36`.
- `Panneau\Fields\Blocks` is built on Panneau's single traversal of nested fields ([folkloreinc/laravel-panneau#341](https://github.com/folkloreinc/laravel-panneau/issues/341), [#251](https://github.com/folkloreinc/laravel-folklore/pull/251)): it describes its blocks with `fieldSets()` and `levels()`, and keeps the ids of blocks on save in `prepareValue()`, instead of overriding `serialize()` and `fieldsOfBlock()`, which Panneau removes. The JSON of an item and the saved values are the same. To upgrade:
  - A subclass of `Blocks` that caches its types in `$this->types` caches them in a property of its own (see `PlacedBlocks` in the [architecture](docs/architecture.md#page-fields)). `$this->types` is now a private property of Panneau's `Repeater`: reading or writing it throws an `Undefined property` error, and the admin answers with a 500.
  - A field of a site that overrides `serialize()` deletes the override, or overrides `serializeValue()`: Panneau's `Field::serialize()` is final.
- `Panneau\Fields\Blocks` no longer turns the relations and media of blocks into references: Panneau's `ItemSerializer` does it at every level, within the scope of the request, links included ([#218](https://github.com/folkloreinc/laravel-folklore/issues/218)). The JSON of an item is the same. `Blocks::preload()` and `EntitiesRepository::preloadFields()` are removed, and the adapter no longer implements Panneau's `PreloadsFields`: Panneau finds the references of a list at once itself. `Blocks::serialize()` called alone gives the values of the blocks, not references; serialize an item with Panneau's `ItemSerializer` for those.
- The pages repository fills a page's data from the page model's schema, with `JsonData::fill()`, instead of the 1.x fill (`$jsonAttributeFillable = '*'`) ([#213](https://github.com/folkloreinc/laravel-folklore/issues/213)). It stores the keys that the schema declares, and refuses the others when the root is closed (`additional(false)`): a key of the input that is neither fillable nor in the schema is no longer stored in `data`. Add the keys that a site's pages store to its page model's schema, or declare `protected $jsonAttributeFillable = '*';` in its pages repository to keep the 1.x fill ([upgrade](docs/upgrade.md#pages-and-blocks)). A block saved through it has its `type` first, then its `id`, as `JsonData::fill()` stores the objects of a union.

### Added

- `folklore:upgrade --data-only` upgrades the data only, the rows of `medias_pivot` and the blocks, without reading or writing `config/site.php`, for the databases of the site's environments: a server whose data differs from the copy the config was made on no longer rewrites the file in its release directory ([#228](https://github.com/folkloreinc/laravel-folklore/issues/228)). It combines with `--dry-run`, and refuses `--check` and `--schemas`. The [upgrade guide](docs/upgrade.md) runs it on each environment's database. A run that writes nothing in `config/site.php` no longer warns about a cached configuration.

### Changed

- The public API of 2.0 is marked ([#211](https://github.com/folkloreinc/laravel-folklore/issues/211)): semver covers the classes that [architecture.md](docs/architecture.md#public-api) lists, which `tests/Unit/PublicApiTest.php` keeps in step with the code. Every other class carries `@internal`, as do the plumbing methods of the public classes (the 2.0 helpers of `Repositories\Entities` and of the repository traits, the constructors of `Pages\BlocksType` and `Pages\BlockLevel`, the `boot*()` and `register*()` methods of `ServiceProvider`…): a site that calls, extends or overrides them may break on any release. The 1.x value objects and plumbing classes (the Customer.io and Google services and their value objects, `Support\Csv`…) are `@internal` now and become `final` in 3.0. Frozen 1.x API is `@deprecated`, removed in 3.0: `Contracts\Eloquent\HasJsonDataRelations` and `HasJsonDataColumnExtract` (declare `jsonDataSchema()`), `Contracts\Repositories\Blocks`, `Support\Concerns\SyncRelations`, the legacy media resources (`ImageSizeResource`, `MediaFileResource`, `MediaMetadataResource`), `assets:view`, `LocalMiddleware` and `Repositories\Entities::getJsonAttributeName()`. They don't log a deprecation yet.
- The medias repository downloads a media from a URL only from the hosts listed in `site.medias.download.allowed_hosts`. `null`, the default, and an empty list now allow no host, where they allowed every host: a URL written to a media path is written `null` (an `InvalidJsonReference` under `JsonData::enforceMap()`) and `createFromPath()` with a URL returns `null`, without a request. `MediaReferences::acceptedForms()` leaves out `url` until the list has a host, whatever `site.medias.references.accept` says, and the repository's new `allowsDownloads()` tells whether it has one. **A site that relied on downloads from any host sets the list** to the hosts it takes medias from, or to `'*'` to allow every host name explicitly ([upgrade guide](docs/upgrade.md#medias), [json-data.md](docs/json-data.md#accepted-forms)). Blank entries of the list are ignored.

### Fixed

- For `media://` references by id in a column that no model casts with `JsonDataCast`, `folklore:upgrade --check` advises `mediatheque:upgrade --references=<table>.<column> --reference-key=media`, and says it needs the mediatheque 2.0.0-alpha.19 or later: without `--reference-key=media`, the mediatheque also rewrites the `medias://<id>` references, which an upgraded site keeps until its front ends read `media://` ([#231](https://github.com/folkloreinc/laravel-folklore/issues/231)).
- `folklore:upgrade` reads the rows after one that can't be read when it decides `medias.reference_key`, instead of leaving the rest of the column, and, when it finds no `medias://` reference, the plan lists the rows it couldn't read, by column, with the error, instead of saying nothing ([#228](https://github.com/folkloreinc/laravel-folklore/issues/228)). `StoredReferencesCheck::locations()` gives them in a new optional `$unreadable` argument.
- `folklore:upgrade --check` reports the `id`, `type` or `handle` of a block's data that differs from its row's only for the blocks that the conversion reaches, not for an orphan block or one that only an owner the conversion doesn't read links, which kept a to-do that no run could clear. It reports the blocks converted by an earlier alpha whose object lost such a value, which is still in the row's `data` of `blocks`, with the key to copy it under before dropping the table ([#230](https://github.com/folkloreinc/laravel-folklore/issues/230)).
- `Folklore\Pages\BlockPaths` keeps the lists of blocks of a variant of a union to the objects of that variant ([#217](https://github.com/folkloreinc/laravel-folklore/issues/217)). `in()` and `of()` write a condition on the union's discriminator after its segment (`sections.*[type=gallery].items`, `[kind=story].body` for a union at the root), and `map()` only maps the values of the matching variant. Before, a list of blocks in one variant was applied to another variant's value under the same key: `GivesBlockIds` gave ids to items that aren't blocks, `DuplicatesEntities` renewed them, and `folklore:upgrade` counted or converted them; two variants with different lists at the same path both used the last one. The condition is `BlockPaths`' own notation, independent of the reference paths of `folklore/laravel-json-data`. Paths outside a union are unchanged.
- `folklore:upgrade --check` advises the rewrite of `media://<id>` references to uids that the mediatheque's upgrade guide gives, instead of `json-data:rewrite-references --from=media --to=medias`, which kept them by id: `json-data:rewrite-references --from=media --from-column=id --to=media` for a column that a model casts with `JsonDataCast`, and `mediatheque:upgrade --references=<table>.<column>`, with the column's table and name, for a column that no model casts with it, which `json-data:rewrite-references` can't read ([#231](https://github.com/folkloreinc/laravel-folklore/issues/231)).
- `folklore:upgrade --check` reports the integer identifiers of a key read by uid, such as `media://12`, as breaking even when other identifiers of the same key match, as `media://<uid>` beside them after a rewrite that stopped partway: they were reported as references to deleted rows, an info. The identifiers that aren't integers and match nothing are still reported as info, with their own count ([#227](https://github.com/folkloreinc/laravel-folklore/issues/227)).
- `folklore:upgrade` reads every row of the JSON columns to decide `site.medias.reference_key`, instead of the first `--limit` rows (1000 by default): a site whose `medias://` references are all past them, as in a table of imported content, now gets the key set to `medias`, instead of writing `media://` while its front ends read `medias://`. It stops reading a column at its first `medias://` reference ([#228](https://github.com/folkloreinc/laravel-folklore/issues/228)).
- The `repository` auth provider resolves users within the users repository's query context, as its finds do ([decisions/0017](docs/decisions/0017-finds-apply-the-query-context.md)): `retrieveById()`, `retrieveByToken()` and `retrieveByCredentials()` apply the default resolver's context (`QueryContextResolver`) and the global query (`withGlobalQuery()`), and so does `findByEmail()`. With a tenant resolver, a session, a remember-me cookie or a login only finds the users of the current tenant. A site without a resolver or a global query on its users repository sees no change. `retrieveByCredentials()` keeps the rules of Laravel's Eloquent provider: every credential but the password is a condition, an array one a `whereIn`, a closure receives the query. Its conditions are on the columns of the model's table. A resolver that reads the authenticated user (`Auth::user()`) gets none while the provider retrieves it for the guard, and gives its context without one.
- No file of the package imports a class of an application (`App\`) or of another project (`Urbania\`) anymore: the PubSubHubbub manager, now removed, named them in its docblocks ([#221](https://github.com/folkloreinc/laravel-folklore/issues/221)).
- `folklore:upgrade --check` reads the declared paths of a column from `folklore/laravel-json-data`, which resolves them against each stored value, instead of matching their patterns itself: with a release of `laravel-json-data` whose paths in a union carry a condition on the type (`blocks.*[type=text].image`), the references in blocks are still counted as declared, instead of being reported at undeclared paths.
- The `panneau` module reads the locales of the current panel, which a panel of `panneau.panels` may replace, instead of the global `panneau.locales`: the localized values of the standard resources (`EditsFields::localized()`) and the slugs of `PageSlug` are in the locales that the form shows. `Folklore\Panneau\AdminLocales::current()` gives them, through laravel-panneau's `Panels::config('locales')`, or `panneau.locales` with a laravel-panneau that has no panels (below 5.0.0-alpha.33) ([#219](https://github.com/folkloreinc/laravel-folklore/issues/219)). The [architecture](docs/architecture.md#panneau-5-plugin) says where a site sets its locales, and what happens when the admin's and the site's differ.
- The modules check the packages that their code uses ([#214](https://github.com/folkloreinc/laravel-folklore/issues/214)): the `medias` module checks `Folklore\Image\PendingImage`, of laravel-image 2, and `composer.json` conflicts with laravel-image below 2.0.0-alpha.1. The `pages` module no longer requires `folklore/laravel-locale`, which no class of it uses: without it, the pages migration and the slugs of pages take the site's locales (`site.locales`, then `json-data.locales`) instead of `locale.locales`. laravel-locale stays suggested, for the localized routes and the view composers.
- The pages repository reads and writes the model of `site.pages.model`, not always `Folklore\Models\Page`, so that a site's page model, its schema, its `$entitiesByType` and its closed root apply on every save and every list ([#213](https://github.com/folkloreinc/laravel-folklore/issues/213)).
- The 1.x entities backed by a model, `Entities\Page` and `Entities\User` (and the organisations' entities, since removed), return their model's entity key as their `id()` when the model implements `HasEntityKey`, as `ModelEntity` does, so that `findById($entity->id())` finds them: a site's page model that extends the module's with an entity key no longer fails to be found after it is created, nor to be created through the Panneau adapter. `to_id()` gives the key of such an entity's model, the value of a foreign key, so the params of `QueriesRelations` take these entities ([#212](https://github.com/folkloreinc/laravel-folklore/issues/212), [decisions/0015](docs/decisions/0015-entity-key.md)). Nothing changes for a model that doesn't implement `HasEntityKey`.
- The base repository qualifies the column of the entity key with the model's table in `findById()`, `update()`, `destroy()`, `valueById()` and the `ids` and `except` of `queryEntities()`, so a repository whose `buildQueryFromParams()` joins a table with the same column, such as `id`, no longer fails with an ambiguous column ([#215](https://github.com/folkloreinc/laravel-folklore/issues/215)).
- `folklore:upgrade --check` finds the rows of other tables (`medias_pivot`…) linked to a site's own block model ([#229](https://github.com/folkloreinc/laravel-folklore/issues/229)). Besides the morph alias of `Folklore\Models\Block`, it counts the morph types of a subclass of it, or of a model whose table is `blocks`. The rows whose morph type is no model of the morph map and no class, as a block model removed before the conversion leaves them, and whose morph id is the id of a row of `blocks`, are listed by type in a separate finding, to check by hand. Both keep `blocks` and `blocks_pivot` from being reported as droppable: the media attached to blocks outside their data were lost when the tables were dropped.
- `folklore:upgrade` no longer loses an `id`, a `type` or a `handle` in a block's data that differs from its row's (the id of an embedded video, a handle other than the row's) when it converts a `blocks://` reference into the block's object: the value is kept under `legacy_id`, `legacy_type` or `legacy_handle`, or with a suffix (`legacy_id_2`, …) when the data already has that key, and the object's `id`, `type` and `handle` still come from the row. `--check` and `--dry-run` list these blocks, by id, with the key of each value, as a to do ([#230](https://github.com/folkloreinc/laravel-folklore/issues/230), [upgrade guide](docs/upgrade.md#what-folkloreupgrade-does)).

## [2.0.0-alpha.19] - 2026-12-01

The duplicate of Panneau 5 and the search through Laravel Scout on Folklore repositories, both opt-in, the blocks of a list loaded in a few queries, and fixes to `folklore:upgrade --check`, the ids of nested blocks and the reference commands of a site that extends the pages module's models. No breaking change since alpha.18.

### Added

- The duplicate of Panneau 5 on Folklore repositories ([#156](https://github.com/folkloreinc/laravel-folklore/issues/156), [decisions/0027](docs/decisions/0027-duplicating-entities.md)): the `panneau` module's adapter implements `Duplicable`, for the resources that opt in with `duplication()` on a repository that copies its entities, with the new `Contracts\Repositories\DuplicatesEntities` and the `Repositories\Concerns\DuplicatesEntities` trait. The copy has the entity's attributes and JSON data, its blocks with new ids at every level, the same media under the same handles, the relations of the duplication and the free slugs Panneau gives, in one transaction. The pages repository implements it: a copy of a page isn't published and has no handle. Nothing is duplicable until a resource opts in; the standard `Pages` resource doesn't. `BlocksType::withNewIds()` gives new ids to a list of blocks.
- The typed query (`queryEntities()`) searches through Laravel Scout when a repository sets `protected $searchesWithScout = true;` and its model uses `Searchable` ([#190](https://github.com/folkloreinc/laravel-folklore/issues/190)): the search takes the keys of the engine's hits (`searchKeys()`, within `$searchKeysLimit`, 1000 by default), and the other params, the `ids`, the exclusions, the sorts and the pagination apply in the database to those keys, with an exact total. Without a sort, the entities keep the engine's order of relevance. Such a repository can now implement `SearchesEntities`, so that its Panneau 5 resource has a search. A repository can override `searchKeys()` to search otherwise. `get()` and the repositories that don't opt in don't change, and `laravel/scout` stays optional.

### Changed

- `config/site.php` documents every key in its own comment block, with the `Modules` block before `modules`, and gains the keys that the package read without listing them: `medias.references.accept` (`null`), `medias.references.other_key` (`true`) and `medias.download.allowed_hosts` (`null`), with their defaults, and `medias.download.max_size`, in a comment, since a value would replace the medias repository's `$downloadMaxSize` (1 GB) ([#116](https://github.com/folkloreinc/laravel-folklore/issues/116)). Nothing changes for a site: the defaults are those of the code. A site that publishes its config can copy them.

### Fixed

- A `Blocks` field of the `panneau` module inside a `Group` or a `Repeater` (`sections.*.blocks`) keeps the ids of its blocks when they are saved again, instead of giving them new ids on every save: the ids a block can keep are those of the item's blocks at the path of the field, and no longer those of the item's `blocks()` for any field named `blocks`. A block can move from one block of the repeater to another with its id. An id is kept once in a save, by every `Blocks` field of the form together, and never when the item doesn't have it there ([#198](https://github.com/folkloreinc/laravel-folklore/issues/198)).
- `folklore:upgrade --check` no longer reports as references the strings like `media://12` at the paths of a column cast with `JsonDataCast` that its model doesn't declare, such as the ids of another system in a document of an external format: the cast neither reads nor writes them, and neither does `json-data:rewrite-references`, so they no longer count in the breaking findings of their key, nor advise that rewrite, nor make `folklore:upgrade` set `site.medias.reference_key` ([#201](https://github.com/folkloreinc/laravel-folklore/issues/201)). They are listed as info with their paths, apart from the references at declared paths, and the check says whether the column declares other paths or none.
- `folklore:upgrade --check` no longer reports the classes that the `panneau` module gained since the check was written as removed 1.x code: `Resources\Pages`, `Resources\Users`, `Resources\Medias`, `Resources\Concerns\EditsFields`, the policies, the roles and the `Role` field ([#197](https://github.com/folkloreinc/laravel-folklore/issues/197)). Without Panneau 5, `Folklore\Panneau\Resources\Medias` is reported as the 1.x resource, with the 1.x fields of the same names.
- `folklore:upgrade --check` no longer reports the `Contact`, `Person` and `Contactable` contracts as removed: 2.0 keeps them, and the `customerio` module reads a customer's email and phone through `Contact` ([#166](https://github.com/folkloreinc/laravel-folklore/issues/166)).
- `folklore:upgrade --check` no longer reports `new ImageSize($image, $size['id'], $format)`, whose second argument is already the name of a size, nor the `setFilters()` of other libraries: it is reported in the files that name Folklore's `Image` entity or contract, and in the views ([#166](https://github.com/folkloreinc/laravel-folklore/issues/166)).
- `folklore:upgrade --check` no longer reports the lines of a subclass of `MediaResource` that call `$this->entity()`, which is what the Rector rule writes, and reports as breaking a `parent::toArray()` called with something else than the request, as `parent::toArray($this)` ([#149](https://github.com/folkloreinc/laravel-folklore/issues/149)).
- `folklore:upgrade --check` reports `parsecsv/php-parsecsv` as missing for a site that names the contract `Folklore\Contracts\Services\Google\Drive`, or calls `loadCsvFromSheetUrl()`, not only the service's class. The findings of the packages that a class of the site needs list the lines, and the fix gives the version (`composer require parsecsv/php-parsecsv:^1.3`) ([#184](https://github.com/folkloreinc/laravel-folklore/issues/184)).
- `json-data:rewrite-references` and `json-data:sync-references` no longer read the pages of a site as the module's `Folklore\Models\Page`, with the module's declarations, when a model of the site extends it on the same table: `sync-references` dissociated the parent of the pages whose `data.parent` isn't a reference ([#133](https://github.com/folkloreinc/laravel-folklore/issues/133)). The pages module leaves out its `Page` and `Block` when a model of `app/Models` extends them, adds the model of `site.pages.model` when it isn't in `app/Models`, and leaves out the deprecated `Block` once its table is dropped.
- The `Blocks` field of the `panneau` module finds the related items and the media of the blocks of a list at once: one query per related resource or library for every row and every level of blocks, nested blocks included, before Panneau serializes the list (`EntitiesRepository` implements Panneau's `PreloadsFields` and calls `Blocks::preload()`). `GET /pages` with a page whose blocks relate to sections and images, at the top and in a stack, went from 14 queries to 6, and from 50 to 6 with four such pages; one such page alone, from 13 to 5. A repository that implements `ChunkedQuery` finds them without counting them ([#134](https://github.com/folkloreinc/laravel-folklore/issues/134)).

## [2.0.0-alpha.18] - 2026-11-30

The block types move to `site.blocks`, and blocks go in the JSON of models other than pages, converted by `folklore:upgrade` ([#194](https://github.com/folkloreinc/laravel-folklore/issues/194), [decisions/0026](docs/decisions/0026-blocks-in-other-models.md), [upgrade](docs/upgrade.md#blocks-of-other-models)). No breaking change since alpha.17.

### Added

- `site.blocks`: the block types of the site (`types`) and their depth (`depth`), for the pages and the other models, with or without the pages module.
- `Json::blocks($depth = null)` and `BlockRegistry::listSchema()`: a list of blocks in any `jsonDataSchema()`, a `Folklore\Pages\BlocksType`, which `onlyTypes()`, `exceptTypes()` and `depth()` restrict as the `Blocks` field of Panneau. The page's schema uses it. A container type restricts its own blocks the same way (`$level->blocks()->exceptTypes('stack')`); the restriction of a list doesn't apply to the blocks of its blocks. `Folklore\Pages\BlockPaths::of($model)` gives the lists of a model, found in its schema.
- `Folklore\Repositories\Concerns\GivesBlockIds`: a repository gives an id to each block without one in its model's lists, at every level, as the pages repository does, which uses it.
- `folklore:upgrade` converts the `block://` and `blocks://` references of the blocks of every model whose schema declares blocks, at every path and every level, soft-deleted records included, and syncs the media of their blocks to the record. `--dry-run` counts by model and by path, with the rows of `blocks_pivot` that stay by owner type. A block referenced more than once is reported, and the blocks aren't converted unless `--copy-shared-blocks` is given.
- `folklore:upgrade --check` details the block data: `blocks_pivot` by owner type, with what the conversion covers; the references outside the converted lists; the orphans; the broken references and pivot rows; the shared blocks, by the references and by the pivot; the deepest nesting against the depth of each list; the types that a list doesn't offer and the keys stored per type; the other tables linked to blocks; the deprecated `site.pages.blocks`. It says that `blocks` and `blocks_pivot` can be dropped only once every block is in its owner's JSON, no `block://` or `blocks://` is left in any JSON attribute of the models at any key, and no other table links rows to blocks; it still lists then the orphans, and the rows of `blocks_pivot` of owners deleted for good. It reads `blocks` on the connection of the models that hold blocks, as the conversion does.
- `folklore:upgrade` and `--check` find the blocks of blocks where the schema of their type declares them, under any key (`columns.*.items`), or under `blocks` for a type the site doesn't have, and report the references elsewhere in a block's data.
- The conversion writes each record's JSON and its relations in one transaction, and syncs again the relations of a converted record that aren't synced, as after a run that stopped; `--dry-run` counts them. A record that references a row of `blocks` whose data can't be read is left as it is, rather than get an empty block, and both commands list those rows; a data encoded twice is read. A block referenced where a copy of it was converted before, by an earlier alpha, is a shared block. A reference to a parent block is counted apart from the missing ones. The empty objects of the JSON stay `{}`.
- `--check` reports the attributes whose schema declares blocks without `JsonDataCast`: the conversion leaves them out, since the cast syncs the media of their blocks.

### Changed

- The ids of nested blocks (`BlockRegistry::withIds()`, `GivesBlockIds`) are given where the schema of each block's type declares blocks, under any key (`columns.*.items`), not only under `blocks`.
- A `Blocks` field of the `panneau` module without `maxDepth()` has the depth of `site.blocks.depth` (3 by default), as `Json::blocks()`.
- `folklore:upgrade` stops before it writes when the schema of a model can't be read (`Folklore\Pages\InvalidBlockSchema`), and `--check` reports it as breaking: the blocks of the model would be left out.
- The output of `folklore:upgrade` lists the blocks by model, under **Blocks** instead of **Pages**, and the rows of `blocks_pivot` of blocks that a converted record already holds are no longer counted as left on a second run.

### Deprecated

- `site.pages.blocks`: move its `types` and `depth` to `site.blocks`. It is read while `site.blocks.types` is empty; when both have types, `site.pages.blocks` is ignored. `folklore:install` keeps writing the standard types there while the site declares its types there.

## [2.0.0-alpha.17] - 2026-11-26

### Fixed

- The `Blocks` field of the `panneau` module gives media references (`{ id, resource, label, media, transform }`) for the media and image fields of the repeaters and groups within a block too, at any depth (the fields of a repeater, or of each type of a typed repeater), so the app shows their thumbnails: they kept their stored `{ id }`. Their media are found in the same query per library as those of the blocks' own fields ([#191](https://github.com/folkloreinc/laravel-folklore/issues/191)).

## [2.0.0-alpha.16] - 2026-11-13

The Customer.io client takes the newer secret keys (`sk_…`) for the Track API. No breaking change since alpha.15.

### Fixed

- `CustomerIo\Client` authenticates the Track API (`/api/v2/entity`, `/api/v1/events`) with the App API key as a bearer token when it is one of Customer.io's newer secret keys (`sk_…`): the Track API refuses these keys, and their public `pk_…` counterparts, in the site id pair. Classic keys keep the site id and tracking key.

## [2.0.0-alpha.15] - 2026-11-09

The crop chosen in the admin for the image of a block is kept and rendered, and the URL of pages is declared `notInForm()`. Needs `folklore/laravel-json-data` 1.0.0-alpha.10, `folklore/laravel-panneau` 5.0.0-alpha.16 and `@panneau/*` 5.0.0-alpha.28 or later.

### Breaking changes

- The panneau module needs `folklore/laravel-panneau` 5.0.0-alpha.16 or later, for `notInForm()`: Composer refuses older 5.0 alphas.

### Added

- `Json::media(transform: true)`: a media reference that keeps the edits of the image for this use (the `transform` of the admin's media value: crop, rotation, flips, focal point), stored as `{ "id": "media://…", "transform": {…} }` when there are some, and as the `media://` reference otherwise. It is a reference with properties of `folklore/laravel-json-data` ([#181](https://github.com/folkloreinc/laravel-folklore/issues/181), [docs](docs/json-data.md#media-references-with-their-edits)).
- `Folklore\Entities\Image::fromValue()`: the image of a value of JSON data, a media or a reference with its edits, and `withTransform()` and `transform()`: an image with edits gives the URL and the sizes of the edited image, as laravel-image renders it, signed without expiry, since strict mode serves a transform only signed. With `site.medias.image_urls` set to `legacy`, the 1.x URLs can't crop, and keep the original ([#181](https://github.com/folkloreinc/laravel-folklore/issues/181)).

### Fixed

- The image and gallery blocks keep the crop chosen in the admin (its `transform`), which was lost on save: their schema declares `Json::media(transform: true)`, the admin reads it back, and `ImageBlock::image()` and `GalleryBlock::images()` render it. Stored `media://` references keep working, without conversion. A site's own image blocks keep the crop once they declare `Json::media(transform: true)` and read the image with `Image::fromValue()`; a front end that reads the stored JSON gets `{ "id", "transform" }` for an edited image ([#181](https://github.com/folkloreinc/laravel-folklore/issues/181), [upgrade](docs/upgrade.md)).
- The `url` field of the pages resource, there for the subtitle of its items, no longer shows at the bottom of the form: Panneau appends the fields that `layout()` doesn't place, and the field is now declared `notInForm()` (panneau-js decision 0071) instead of a condition that is never true. The admin needs the `@panneau/*` release that reads `notInForm`: earlier ones show the field at the bottom of the form again.

## [2.0.0-alpha.14] - 2026-11-06

The card of a page, such as its parent, shows the page's URL under its title, with `folklore/laravel-panneau` 5.0.0-alpha.15 or later.

### Added

- The pages resource gives the URL of each page (`url`, read-only, not in the form) as the subtitle of its items (`itemSubtitle()`): the card of a selected page, such as the `parent`, shows it under the title. References carry it with `folklore/laravel-panneau` once it gives `itemSubtitle` (folkloreinc/laravel-panneau#194).

## [2.0.0-alpha.13] - 2026-11-05

The standard resources of a site's admin ([decisions/0025](docs/decisions/0025-standard-resources.md)): pages with blocks, users and medias, which a site extends, standard block types, default roles, and `folklore:install`, which writes them in a site. They need `folklore/laravel-panneau` 5.0.0-alpha.14 or later.

### Added

- The standard resources of the panneau module, which a site extends, even with an empty class, and registers: `Folklore\Panneau\Resources\Pages` (title, required, editable slug, optional description, parent and blocks, localized, with the publication at the bottom of the form, a list sorted by title and publication with search, and saves that keep the locales the admin doesn't edit), `Users` (name, unique email, password hashed by the repository, role; a list sorted by name and email) and `Medias` (a media library of images, videos and documents, in a gallery and a table). Each field has its own method, and `Resources\Concerns\EditsFields` adds, inserts, replaces and removes fields without copying `fields()`. They need `folklore/laravel-panneau` 5.0.0-alpha.14 or later ([#173](https://github.com/folkloreinc/laravel-folklore/issues/173), [decisions/0025](docs/decisions/0025-standard-resources.md)).
- Standard block types in `Folklore\Entities\Blocks`, chosen from a survey of the sites' blocks: text, heading, image, gallery, quote, button and embed, each with a closed schema, accessors and its admin fields (`Contracts\Pages\DeclaresBlockFields`). The `BlockTypes` registry offers the types of `site.pages.blocks.types` whose class declares its fields, before the registered ones ([#173](https://github.com/folkloreinc/laravel-folklore/issues/173)).
- Default roles for the roles module of `laravel-panneau`: `Panneau\Roles\DefaultRoles::ROLES` (`admin` and `editor`), `Panneau\Roles\UserRoleStore` on the users' `role` column, the `Panneau\Fields\Role` field and the policies of the standard resources (`Panneau\Policies`) ([#173](https://github.com/folkloreinc/laravel-folklore/issues/173)).
- The labels of the panneau module in French and English (`folklore::panneau.*`).
- `php artisan folklore:install [--only=pages,users,medias] [--dry-run] [--force]` writes in a site the classes of the standard resources, which extend the package's: `App\Panneau\Resources\{Pages,Users,Medias}`, the contracts, entities, models and repositories of pages and users, and the standard block types in `App\Entities\Blocks`. It wires them in `config/site.php` (the modules, `pages.model`, `pages.blocks.types`, `repositories`) and in `App\Providers\PanneauServiceProvider`, created if missing. It skips the files that exist and the values the site set, so it can run again to add a resource, and reports the site's classes that don't extend the package's yet, without rewriting them. Its stubs and those of the `make:*` commands are published with `vendor:publish --tag=folklore-stubs` ([#173](https://github.com/folkloreinc/laravel-folklore/issues/173)).
- `site.repositories`: the site's repositories by contract, bound after `app.repositories` ([#173](https://github.com/folkloreinc/laravel-folklore/issues/173)).
- The pages repository searches the titles in every locale of the site (`search`, `SearchesEntities`), and sorts `title` in the current locale. The base repository maps a name of the `order` param to a column, such as a value of the JSON data (`$orderColumns`, with `{locale}`), and `Support\OtherLocales` keeps the locales that a save of translatable values doesn't give ([#173](https://github.com/folkloreinc/laravel-folklore/issues/173)).

## [2.0.0-alpha.12] - 2026-11-05

### Breaking changes

- The panneau module requires `folklore/laravel-panneau` 5.0.0-alpha.5 or later, for the libraries of `media` fields: its pre-releases below 5.0.0-alpha.5 conflict.

### Fixed

- The `media` and `image` fields of blocks (`Folklore\Panneau\Fields\Blocks`) give media references, `{ id, resource, label, media, transform }`, as these fields do at the top of a resource, so that the admin shows the preview of their image: the media models that a block's data resolves, and the `{ id, resource, transform }` it stored, found within their library's scope with one query per library for the whole list. They gave the media model as is, or the stored value without its `media` ([#170](https://github.com/folkloreinc/laravel-folklore/issues/170)).

## [2.0.0-alpha.11] - 2026-11-05

### Fixed

- `folklore:upgrade` reads the stored JSON of each model (its references, and the shape that `--schemas` converts) by key, in chunks of 500 rows, instead of with a cursor that MySQL buffers whole: `--limit=0` no longer runs out of memory on a large table. `--limit` still stops after that many rows in key order ([#167](https://github.com/folkloreinc/laravel-folklore/issues/167)).

## [2.0.0-alpha.10] - 2026-11-05

Fixes for sites upgraded from 1.1: image sizes can keep their 1.x URLs until a site moves to presets (`site.medias.image_urls`, #162, [decisions/0024](docs/decisions/0024-legacy-image-size-urls.md)), and a media created without a file keeps its type (#161).

### Added

- `site.medias.image_urls`: `presets` (the default) gives each image size the 2.x URL of its `laravel-image` preset, as before; `legacy` gives the sizes of `image.sizes` the 1.x URLs (`-filters(large)`) and dimensions of 1.1, which `Route::imageLegacy()` serves, so an upgraded site keeps the URLs its front ends and caches use. `folklore:upgrade --check` reports a site whose image sizes would change URL with no `Route::image()` to serve them, and `folklore:upgrade` sets `legacy` for it ([decisions/0024](docs/decisions/0024-legacy-image-size-urls.md), [#162](https://github.com/folkloreinc/laravel-folklore/issues/162)).

### Fixed

- The medias module's `Models\Media` fills `type` again, as 1.x did: a media created without a file through the medias repository (`create(['type' => 'audio', ...])`), such as a remote media whose source is a URL, keeps its type instead of failing on the `NOT NULL` column. `createFromFile()` and `updateFromFile()` keep the type the mediatheque detects, and ignore a `type` in their data ([#161](https://github.com/folkloreinc/laravel-folklore/issues/161)).

## [2.0.0-alpha.9] - 2026-11-03

Blocks in the page's JSON ([decisions/0023](docs/decisions/0023-blocks-in-the-page.md)). Requires laravel-json-data 1.0.0-alpha.6, for `Json::union()`.

### Breaking changes

- The pages module stores a page's blocks in its `data.blocks`, as objects with an `id`, a `type` and a `handle`, instead of rows of `blocks` linked through `blocks_pivot`. Run `folklore:upgrade`, which converts them ([docs/upgrade.md](docs/upgrade.md#pages-and-blocks)).
- `Folklore\Entities\Block` is built from the block's object, not from a model, and no longer implements `HasModel`. A block entity of a site that read `$this->model` reads `$this->data`, `handle()` or `blocks()`.
- `Folklore\Models\Page` declares its data with `jsonDataSchema()` and the cast of laravel-json-data; `getJsonDataRelations()` and `blocks()` are removed. Its parent is a `page://` reference, `parent://` before: `folklore:upgrade` rewrites them.
- The pages repository no longer takes the blocks repository, and doesn't load `blocks`.
- The Panneau adapter's version of an entity no longer adds the attributes of its blocks: they are in the page's data.

### Added

- `site.pages.blocks.types`, the entity class of each block type, which declares the schema of its data (`DeclaresBlockSchema`), and `site.pages.blocks.depth` (3): a page's blocks are a union of these types, closed, validated per type by `Json::rules()`, with their references at every level.
- The `page` key of JSON references, mapped to `site.pages.model`.
- `folklore:upgrade` converts the blocks of `blocks_pivot` into the pages' JSON, and `parent://` into `page://`; `--dry-run` counts them.

### Deprecated

- `Folklore\Models\Block`, `Folklore\Repositories\Blocks` and their contract, kept for the conversion until 3.0.

## [2.0.0-alpha.8] - 2026-11-02

The upgrade of the 1.x JSON declarations to schemas, `folklore:upgrade --schemas`, run on two 1.1 sites ([#150](https://github.com/folkloreinc/laravel-folklore/issues/150), [#152](https://github.com/folkloreinc/laravel-folklore/issues/152)), `withJsonReferences(depth:)` ([#153](https://github.com/folkloreinc/laravel-folklore/issues/153)), and fixes to pages routes, users' passwords, the Panneau adapter and `folklore:upgrade --check`. Requires laravel-json-data 1.0.0-alpha.5.

### Breaking changes

- A repository that declares `$jsonAttributeFillable` fills its model the 1.x way even when the model has a schema, instead of with `JsonData::fill()`: so a model converted from the 1.x declarations stores what it stored, the keys outside its schema included. A repository that declared both and relied on `JsonData::fill()` removes `$jsonAttributeFillable` and `$jsonAttributeExclude` ([#150](https://github.com/folkloreinc/laravel-folklore/issues/150)).
- Requires `folklore/laravel-json-data` `^1.0.0-alpha.5` ([v1.0.0-alpha.5](https://github.com/folkloreinc/laravel-json-data/releases/tag/v1.0.0-alpha.5)): its `json-data:sync-references` reports a `Deleted` (`To delete`) column, and the `delete` option of a 1.x declaration throws on a relation that doesn't own its rows (a `BelongsToMany`, a `BelongsTo`), where it deleted the related models themselves, or the parent. Its other changes are additive: `Json::relation()`, `deletesUnreferenced()`, `paths()`, `--from-column` for `json-data:rewrite-references`, and the sync after a `saved` listener that saves the model again.

### Added

- `folklore:upgrade --schemas` converts the 1.x JSON declarations of a site's models, `getJsonDataRelations()` and `getJsonDataColumnExtract()`, to `jsonDataSchema()`: a schema whose root is `additional(true)` and that compiles into the same declarations, with `Json::media()`, `Json::reference()`, `extract()` and translatable columns. Its `*` segments are lists, maps or translatable nodes as the stored data says, with a `// TODO(folklore-3)` when it doesn't. It leaves, with a TODO that says why, the declarations a schema can't give the same behaviour: methods that read the model or the attribute, unmapped keys, and the options and macros without a node. `--dry-run` writes nothing. `--check` has a "JSON declarations" section that reports what converts and what doesn't, and the repositories that declare `$jsonAttributeFillable` ([docs/upgrade.md](docs/upgrade.md#converting-the-json-declarations), [#150](https://github.com/folkloreinc/laravel-folklore/issues/150)).
- `folklore:upgrade --schemas` converts the declarations that it left before, with the nodes of laravel-json-data 1.0.0-alpha.5: a relation whose key isn't mapped is `Json::relation()`, which writes and resolves it as 1.x, `delete` on a relation that owns its rows is `deletesUnreferenced()`, and a `*` that no stored row decides, or paths that aren't one tree (`cards.*` and `cards.fr.*`), are declared with `paths()`, without a TODO. `--check` no longer gives a `JsonData::map()` to add ([#152](https://github.com/folkloreinc/laravel-folklore/issues/152)).
- `withJsonReferences(depth: 3)`: a repository loads the models that the references of its results resolve to in turn, one level at a time, such as the blocks of a page's blocks and their media, with `JsonData::load()`'s depth ([#153](https://github.com/folkloreinc/laravel-folklore/issues/153), [laravel-json-data#24](https://github.com/folkloreinc/laravel-json-data/issues/24)).

### Fixed

- `site.pages.routes` names routes of pages that aren't localized: `Pages\PageRoutes`, and so the `Page` entity's `url()` and the `PageSlug` field, look a name up as `{locale}.{name}` (`fr.page`) first, as before, then as `{name}` (`page`). A page with a parent is at the `page` route when the site has no `page_with_parent` route, instead of a `RouteNotFoundException` from `url()` and no URL in `PageSlug`'s check, which then doesn't look the parent up. A site whose routes are `Route::get('/{page}')->name('page')` no longer has to override `url()` ([#143](https://github.com/folkloreinc/laravel-folklore/issues/143)).
- `Repositories\Users` no longer hashes a password that is already hashed with the app's hasher and options (`Hash::isHashed()` and `Hash::verifyConfiguration()`), like the value of a form field or a Fortify action that hashes it before the repository: it is stored as it is, as Laravel's `hashed` cast does. Any other value is hashed, a hash of another algorithm included, and so is a number, as a string ([#144](https://github.com/folkloreinc/laravel-folklore/issues/144)).
- The Panneau adapter's version of an entity that has a `blocks()` method without implementing `HasBlocks`, which the `Blocks` field reads all the same, includes the attributes of its blocks, so that an `If-Match` from before a change of a block only is refused ([#134](https://github.com/folkloreinc/laravel-folklore/issues/134)).
- `folklore:upgrade --check` reports a command of a module in a deployment or build file only when `artisan` runs it (`php artisan assets:view`, `{{ $phpBinary }} artisan assets:view`), not `npm run assets:view`, a script named after it or a Blade comment. It says that the table of a model doesn't exist, the mediatheque's when it isn't installed, rather than that it has no column, and reports the integer identifiers of a sample that has other identifiers too as breaking. [docs/upgrade.md](docs/upgrade.md#what---check-reports) says which deployment files it reads ([#136](https://github.com/folkloreinc/laravel-folklore/issues/136)).
- The fix that `folklore:upgrade --check` gives for `Panneau\Contracts\ResourceItem` says that the methods of `Repository` keep it, and that its `use` is reported, until the repository implements `Entities` ([#141](https://github.com/folkloreinc/laravel-folklore/issues/141)).
- `Repositories\Users` keeps the current password when it is updated with an empty one, like a blank password field of a form: the password was mass assigned before being hashed, so the stored hash was overwritten with `null` or `''`.

## [2.0.0-alpha.7] - 2026-10-30

Fixes to the upgrade from 1.1 found on a second site, vini-vins.com: artisan, and so `folklore:upgrade --check`, runs when the 1.x admin sets `PageSlug`'s routes resolver (#138), and the Rector set removes `ResourceItem` from the `extends` and `implements` of a site's contracts while keeping `Repository` and its methods' types compatible with laravel-panneau 1.x (#139). No breaking changes.

### Fixed

- A site that upgrades from 1.1 with laravel-panneau 1.x still boots when its 1.x admin calls `PageSlug::setRoutesResolver()`, so artisan and `folklore:upgrade --check` run: without Panneau 5, `Folklore\Panneau\Fields\PageSlug` is a stub with only that method, which does nothing, deprecated. `--check` reports the call as to do, no longer reports the classes of the Panneau plugin as removed, and reports the 1.x fields `Blocks`, `Page` and `PageSlug` as breaking without Panneau 5, since 2.0 gives their names to Panneau 5 fields ([#138](https://github.com/folkloreinc/laravel-folklore/issues/138)).
- `PanneauContractTypesRector` rewrites `Panneau\Contracts\ResourceItem` and `Repository` in the `extends` of an interface and the `implements` of a class: removed where `Entity` or `Entities` is already there, through another interface or the parent class. Otherwise `ResourceItem` is replaced by `Entity`, and `Repository` stays, since `Entities` asks for more methods with other signatures; `--check` reports it, and the `use` statements of both that the set leaves unused. In a class or an interface that still implements `Repository`, the types of that contract's methods no longer change, so that they stay compatible with laravel-panneau 1.x's `Repository`. The upgrade guide runs the Rector set without `withImportNames()`, which imports every name of the files, and removes the unused imports with Pint's rule alone ([#139](https://github.com/folkloreinc/laravel-folklore/issues/139)).

## [2.0.0-alpha.6] - 2026-10-30

The first part of the Panneau 5 plugin, in the `panneau` module: the adapter of the repositories (#121) and the page fields `Blocks`, `Page`, `Pages` and `PageSlug` (#122). The module needs `folklore/laravel-panneau` 5.0.0-alpha.4 or later. Also fixes to `folklore:upgrade --check` found on a 1.1 site (#130). See [docs/architecture.md](docs/architecture.md#repository-adapter).

### Breaking changes

- A project with `folklore/laravel-panneau` 5.0.0-alpha.1 to 5.0.0-alpha.3 installed updates it to 5.0.0-alpha.4 or later with this package: its older pre-releases conflict, as the panneau module needs its `ChecksSlugs` contract.

### Added

- The panneau module (`site.modules.panneau`), the first part of the Panneau 5 plugin: a Panneau 5 resource returns a repository contract from `repository()`, and the module adapts every repository with the typed query (`QueriesEntities`) with `Folklore\Panneau\EntitiesRepository`. Lists go through `queryEntities()` (filters as the repository's params, sorts as `order`), the resource's `scope()` is the repository's query context (`withGlobalQuery()`), which a filter can't override, creates are rolled back when their entity is outside the scope, public ids are the entities' `id()`, and the version is a hash of the model's attributes. A repository that implements `Contracts\Repositories\SearchesEntities` is searched through its `search` param (`SearchableEntitiesRepository`); the others have no search in Panneau. It needs `folklore/laravel-panneau` 5.0.0-alpha.4 or later, suggested; its older pre-releases conflict ([architecture.md](docs/architecture.md#repository-adapter), [#121](https://github.com/folkloreinc/laravel-folklore/issues/121)).
- `Contracts\Repositories\ChecksSlugs` and its `Repositories\Concerns\ChecksSlugs` trait: whether a slug is taken, in `{field}` or `{field}_{locale}`, within the repository's query context. The Panneau adapter answers the checks of Panneau's unique slugs with it; a repository opts in with the trait.
- `Testing\PanneauRepositoryContractTests`, to check a site's repository through the Panneau adapter.
- The page fields of the Panneau 5 plugin, in `Folklore\Panneau\Fields`, on Panneau's built-in types ([decision 0022](docs/decisions/0022-page-fields.md), [architecture.md](docs/architecture.md#page-fields), [#122](https://github.com/folkloreinc/laravel-folklore/issues/122)):
  - `Blocks`, a `repeater` of typed blocks: the types of the `Folklore\Panneau\BlockTypes` registry, or `types()`, narrowed with `onlyTypes()` and `exceptTypes()`, and nested blocks limited by `maxDepth()`, counted from the field that sets it as in 1.x (3 levels by default). Each block has its `id`, which a save keeps for the item's own blocks only, so that blocks stored through `blocks_pivot` are updated rather than created again. Relations inside blocks are serialized as references, with one query per related resource.
  - `Page` and `Pages`, relations to the `pages` resource. A field restricted to some types of pages relates to a pages resource whose `scope()` has them, instead of 1.x's `withTypes()`.
  - `PageSlug`, Panneau's `slug`, localized and from the `title`, unique unless `notUnique()`, whose check gives the page's URL under its `parent`, and which is disabled for the home page.
- `site.pages.routes`: the names of the routes of pages (`home`, `page`, `page_with_parent`), which the `Page` entity's `url()` and `PageSlug` use, through `Folklore\Pages\PageRoutes`.
- The pages repository reads the `type` param (`type`, `exclude_type`…), for the scope of a resource that offers some types of pages.
- The pages repository implements `ChecksSlugs`, on its `slug_{locale}` columns, across the types of pages. The `ChecksSlugs` trait has `getSlugContextParams()`, to leave params of the context out of the lookup.
- The Panneau adapter's version of an entity with blocks (`HasBlocks`) includes the attributes of its blocks, so that an `If-Match` from before a change of a block only is refused.

### Changed

- `queryEntities()` orders the entities by their entity key after the query's sorts, so that pages are stable when the sorted values are equal.

### Fixed

- The pages and blocks repositories no longer write a block's `id` into its `data` when they update it.
- `folklore:upgrade --check` reports `Folklore\Mediatheque\Support\Traits\HasMedias` as deprecated where the installed mediatheque keeps it as an alias (`laravel-mediatheque` 2.0.0-alpha.11 and later), and as breaking only otherwise ([#130](https://github.com/folkloreinc/laravel-folklore/issues/130)).
- Run before the mediatheque is upgraded, `folklore:upgrade --check` says that its media table has no `uid` column yet and that the mediatheque is upgraded first (`mediatheque:install --upgrade`, `migrate`, `mediatheque:upgrade`), instead of a raw SQL error, and reports the integer identifiers stored under `media://` as breaking without looking them up: 2.0 reads `media://` by uid. [docs/upgrade.md](docs/upgrade.md#steps) gives the order ([#130](https://github.com/folkloreinc/laravel-folklore/issues/130)).
- `folklore:upgrade --check` and `folklore:upgrade` also read the deployment and build files at the site's root (`Envoy.blade.php`, `composer.json`, `package.json`, `.github/workflows`, `.gitlab-ci.yml`, `deploy*.sh`, `Dockerfile*`) for the commands that 2.0 registers only with their module: `php artisan assets:view` in a deployment needs the `assets` module, and `users:create` the `auth` module ([#130](https://github.com/folkloreinc/laravel-folklore/issues/130)).

## [2.0.0-alpha.5] - 2026-10-29

The upgrade path from 1.1: `MediaResource` on laravel-mediatheque's canonical resource with the `legacy` shape of 1.1 as the default (#124), `folklore:upgrade` with `--check`, and the Rector rules (#123). Requires `laravel-mediatheque` 2.0.0-alpha.10 or later, and `folklore/laravel-json-data` `^1.0.0-alpha.4`: require `folklore/laravel-folklore:^2.0@alpha` with `folklore/laravel-json-data:^1.0@alpha`. See [docs/upgrade.md](docs/upgrade.md).

### Breaking changes

- In a subclass of `MediaResource`, `$this->resource` is the mediatheque's media model, not the entity: `entity()` gives the entity. A subclass that overrides `toArray()` declares it `toArray(Request $request): array`, as the mediatheque's does.
- The medias module needs `laravel-mediatheque` 2.0.0-alpha.10 or later, which has the canonical `MediaResource`: older pre-releases conflict.

### Added

- `Folklore\Http\Resources\MediaResource` extends laravel-mediatheque's canonical `MediaResource`. `site.medias.resource` set to `canonical`, or `canonical()` on the resource (`legacy(false)` on a `MediasCollection`), gives the mediatheque's shape: `id` is the uid, `url` the file the media plays, `files` an object by handle, with `status`, `width`, `height`, `duration` and the rest of its fields ([#124](https://github.com/folkloreinc/laravel-folklore/issues/124)).
- `site.medias.resource`, `legacy` by default until 3.0: the shape of 1.1 that front ends written for it read, which `MediaResource` keeps field for field, for each type of media: the internal `id` as a string, `type`, `name`, the original's `url`, `thumbnail_url`, the entity's `metadata` (`pagesCount` for a document), an image's `sizes` from the `laravel-image` presets, and `files` as a list of `id`, `handle` (`thumbnails.0`), `name`, `url`, `mime` and `size`, the original first. `withoutFiles()`, `withoutMetadata()`, `withFilesAsMap()` and `withoutImageSizes()` keep working on it; the first two also apply to the canonical shape ([#124](https://github.com/folkloreinc/laravel-folklore/issues/124)).
- `MediaResource` takes an entity of the medias module or a mediatheque media model, and reads the model's entity for the legacy shape.
- `folklore:upgrade --check` reports what a 1.1 site uses that changes in 2.0, without writing anything, and exits with an error while there is something to do: modules to turn on (including the macros, the Customer.io client and the `repository` auth provider that 1.1 booted for every site), removed modules, packages that 1.1 required, Panneau's contracts used through Folklore's, models that replace `JsonDataCast` with a plain `json` cast and the code that writes their references, the paths and keys of the references stored in JSON columns with the keys that 2.0 doesn't map or whose identifiers don't match (`media://12` by id), `blocks_pivot`, the media API with `MediaResource`'s shape and subclasses, and the deprecated API. The models are loaded in a child process first, so a class that is a fatal error in 2.0 is reported rather than stopping the check. `--path`, `--model`, `--limit` and `--json` adjust it ([upgrade.md](docs/upgrade.md#what---check-reports), [#123](https://github.com/folkloreinc/laravel-folklore/issues/123)).
- `folklore:upgrade` upgrades a 1.1 site: it turns on the modules the site uses in its `config/site.php` (a module whose packages are missing stays off), sets `medias.reference_key` to `medias` when `medias://` references are stored, and moves the rows of `medias_pivot` that 1.x wrote without a handle for the media of JSON data under the `json` handle: for the models whose JSON data syncs a `medias` relation, it syncs the media a row references, then removes their rows without a handle. It edits the site's config file in place, keeping its comments, and leaves the values that aren't literals (`env(...)`) to the site. `--dry-run` says what it would change; `blocks_pivot` is listed as left to do, until the pages module of 2.0 converts it ([upgrade.md](docs/upgrade.md#what-folkloreupgrade-does), [#123](https://github.com/folkloreinc/laravel-folklore/issues/123)).
- Rector rules for the upgrade from 1.1, `Folklore\Rector\FolkloreSetList::UPGRADE_2_0`: `Folklore\Mediatheque\Support\Traits\HasMedias` → `Folklore\Mediatheque\Concerns\HasMedias`, Panneau's `ResourceItem` and `Repository` → Folklore's `Entity` and `Entities` where they type a value, the 1.x names of the JSON data classes → `Folklore\JsonData\`, `$jsonAttributeName` → `$jsonAttributes`, `new Medias($typeFactory)` → `new Medias()`, and in the subclasses of `MediaResource` a typed `toArray()` and the entity through `entity()` ([upgrade.md](docs/upgrade.md#the-rector-rules)). The site requires `rector/rector` itself.
- `MediaUsagesSync::synced()`, set with `JsonData::syncUsing()`, gives the media synced under the `json` handle, so that laravel-json-data's `json-data:sync-references` compares a model's media with its JSON instead of syncing them on every run, and reports them in its `--dry-run` ([laravel-json-data#5](https://github.com/folkloreinc/laravel-json-data/issues/5)).

### Changed

- Requires `folklore/laravel-json-data` `^1.0.0-alpha.4`, for the second callback of `JsonData::syncUsing()` and `json-data:sync-references`, and for reading JSON columns faster: the stored value is flattened once instead of once per pattern ([laravel-json-data#20](https://github.com/folkloreinc/laravel-json-data/pull/20)).

### Fixed

- The files of a media entity (`Entities\Media::files()`) list the original first, as 1.x did, then the others by handle, rather than all of them by handle; without an original, `url()` is the main rendition's rather than the first file's by handle.

## [2.0.0-alpha.4] - 2026-10-23

JSON data comes from [`folklore/laravel-json-data`](https://github.com/folkloreinc/laravel-json-data), which the core requires (`^1.0.0-alpha.2`, from [v1.0.0-alpha.2](https://github.com/folkloreinc/laravel-json-data/releases/tag/v1.0.0-alpha.2); [decision 0021](docs/decisions/0021-json-data-package.md), [#108](https://github.com/folkloreinc/laravel-folklore/issues/108)). Sites change nothing: the 1.x names, declarations and macros keep working on top of it. Its alpha 2 brings the schema of JSON columns ([decision 0020](docs/decisions/0020-json-schema.md), [#111](https://github.com/folkloreinc/laravel-folklore/issues/111)) ([roadmap](docs/roadmap.md#alpha-4-json-data-in-its-own-package)).

### Breaking changes

- The rewrite command is `json-data:rewrite-references`, laravel-json-data's name for it since its alpha 2, instead of `folklore:json-references:rewrite` ([laravel-json-data's decision 0022](https://github.com/folkloreinc/laravel-json-data/blob/v1.x/docs/decisions/0022-command-names.md)). Scripts and deploy steps that call the old name move to the new one.

### Added

- `Json::media()`, with the medias module: a node of JSON data schemas for a media reference, with the key the module writes (`site.medias.reference_key`), synced to `medias` under the `json` handle.
- `Folklore\Eloquent\SiteLocaleResolver`, bound as laravel-json-data's `LocaleResolver`: the locales of translatable schema nodes are `site.locales` (new, `null` by default), else laravel-locale's `locale.locales`, else laravel-json-data's `json-data.locales`.
- The base repository fills a model that has a schema with `JsonData::fill()`, from a flat input, instead of `$jsonAttributeFillable` and `$jsonAttributeExclude`, which keep working for the models without one ([#104](https://github.com/folkloreinc/laravel-folklore/issues/104)). Under `additional(false)`, a key that is neither fillable nor in the schema is refused with `InvalidJsonData`, and nothing is saved.

### Changed

- `JsonData`, `JsonReference`, `JsonReferenceEntry`, `ReferenceContext`, `ReferenceOperation`, `ModelReferences`, `InvalidJsonReference`, `ReferenceNotAllowed`, `ReferenceHandler` and `JsonReferencesRewriteCommand` are laravel-json-data's, under `Folklore\JsonData\`. Their 1.x names (`Folklore\Eloquent\…`, `Folklore\Contracts\Eloquent\ReferenceHandler`, `Folklore\Console\JsonReferencesRewriteCommand`) are aliases, set when the autoloader starts, so `instanceof` and `catch` match under both.
- `Folklore\Eloquent\JsonDataCast` is a subclass of laravel-json-data's cast that keeps the macros.
- `HasJsonDataRelations`, `HasJsonDataColumnExtract` and the macros reach the cast through `Folklore\Eloquent\LegacyJsonDataDeclarations`, on `JsonData::declareUsing()`. The service provider also plugs in entities (`JsonData::unwrapUsing()`), the sync of the media under the `json` handle (`Folklore\Eloquent\MediaUsagesSync`, on `JsonData::syncUsing()`), and the pages models of the rewrite command.
- The rewrite command is registered by laravel-json-data's service provider, which this package registers.
- After a sync, the `medias` relation is unset only when the media were synced, not after the sync of any relation of a model that uses `HasMedias`.
- The [roadmap](docs/roadmap.md) gets the extraction as alpha 4: the Panneau adapter and the rest of the medias module move to alpha 5, the pages module and the Panneau page fields to alpha 6.

### Deprecated

- The 1.x names of the classes that moved, `Folklore\Eloquent\JsonDataCast` and its macros: use the `Folklore\JsonData\` names and handlers. Removed in 3.0.

## [2.0.0-alpha.3] - 2026-10-23

What the pilot needs to move its JSON references onto `JsonDataCast` ([roadmap](docs/roadmap.md#alpha-3-json-references-on-the-cast), [#89](https://github.com/folkloreinc/laravel-folklore/issues/89)).

### Breaking changes

- Under `JsonData::enforceMap()`, `MediaReferences` takes only media models and entities, `media://` references and uids by default (`MediaReferences::STRICT`): a URL, a file or an internal id throws `InvalidJsonReference`. Set `site.medias.references.accept` to `MediaReferences::FORMS` to keep every form. Without `enforceMap()`, every form is still taken ([#85](https://github.com/folkloreinc/laravel-folklore/issues/85)).
- `JsonDataCast` syncs the relations of a model's references when the model is saved with events, however it is saved, not only through the base repository. Only the relations declared in the JSON attributes that changed are synced. The base repository's `syncRelations()` no longer syncs, and no longer calls `refresh()` on the model: the synced relations are unset instead ([#97](https://github.com/folkloreinc/laravel-folklore/issues/97)).

### Added

- `site.medias.references.accept` lists the forms that `MediaReferences` takes (`model`, `reference`, `uid`, `legacy_id`, `file`, `url`); a value of another form throws `InvalidJsonReference` under `JsonData::enforceMap()`, and is written `null` otherwise, without being downloaded or ingested. `site.medias.references.other_key` set to `false` maps only the key of `site.medias.reference_key` ([#85](https://github.com/folkloreinc/laravel-folklore/issues/85)).
- `JsonData::stored($model, $attribute)`: the decoded value of a JSON attribute with its references as stored, for APIs and front ends. A value that isn't saved yet reads as the reference stored before ([#88](https://github.com/folkloreinc/laravel-folklore/issues/88)).

### Fixed

- `MediaReferences` resolves media through the media model's query instead of the `Mediatheque` facade, so that references to media of the database resolve under `Mediatheque::fake()`, which only knows the media it ingested ([#98](https://github.com/folkloreinc/laravel-folklore/issues/98)).
- `JsonDataCast` registered its `saving` listener once per event dispatcher by object id: a new dispatcher that reused the id of one that was gone, as between tests, got no listener, and pending values weren't prepared.

## [2.0.0-alpha.2] - 2026-10-23

Checks for the pilot's database, and docs: no new APIs ([roadmap](docs/roadmap.md#alpha-2-checks-for-the-pilots-database), [#89](https://github.com/folkloreinc/laravel-folklore/issues/89)). The `Entities` contract stays as it is ([#83](https://github.com/folkloreinc/laravel-folklore/issues/83)).

### Breaking changes

- `folklore/laravel-mediatheque` below 2.0.0-alpha.7 conflicts with the package: the medias and pages modules need its `HasMedias` (alpha.6) and its migrations that run on MySQL (alpha.7), and `suggest` didn't enforce a version. A project on an older mediatheque updates it with this package.

### Added

- CI runs the test suite on PostgreSQL 17, where the JSON fixtures' columns are `jsonb` ([#87](https://github.com/folkloreinc/laravel-folklore/issues/87)).

### Changed

- The [roadmap](docs/roadmap.md) gets two alphas before the Panneau adapter, for what the pilot needs on alpha 1: alpha 2 adds checks for its database, alpha 3 moves its JSON references onto the cast. The Panneau adapter and the rest of the medias module move to alpha 4, the pages module and the Panneau page fields to alpha 5 ([#89](https://github.com/folkloreinc/laravel-folklore/issues/89)).

### Fixed

- The base repository passes its `TEntity` to the `Entities` and `QueriesEntities` contracts. A repository contract typed on its entity (`@extends Entities<UserEntity>`) and the base class (`@extends Entities<User, UserEntity>`) no longer conflict in static analysis, and `findById()`, `update()`, `create()` and `queryEntities()` return `TEntity`.
- `create()` throws a `LogicException` when the model it created gives no entity, instead of a `TypeError` on its return type.
- On PostgreSQL, whose `LIKE` is case-sensitive, `findBySlug()` of the organisations repository, `findByEmail()` of the users repository (`whereLikeLiteral()`) and the `search` param of the medias repository are case-insensitive, as on SQLite and MySQL ([#87](https://github.com/folkloreinc/laravel-folklore/issues/87)).

## [2.0.0-alpha.1] - 2026-10-23

The core and `JsonDataCast`, and the medias module on `laravel-mediatheque` 2 and `laravel-image` 2 ([roadmap](docs/roadmap.md#alpha-1-the-core-and-jsondatacast)). The breaking changes are those since 1.1.8; the [upgrade guide](docs/upgrade.md) lists what a site changes.

### Breaking changes

- `findById()`, `update()`, `destroy()` and `valueById()` apply the repository's query context (the global query, `withGlobalQuery()`, the default resolver), without its default params ([decision 0017](docs/decisions/0017-finds-apply-the-query-context.md)). In 1.x they ignored it.
- The typed query method of `QueriesEntities` is `queryEntities()`, not `query()`, which 1.x repositories may define.
- With the medias module on, a media reference resolves by its key whether or not the media is attached to the owner, as every mapped key does; in 1.x, only attached media resolved. `MediaReferences::allowUsing()` scopes it.
- A string at a reference path that isn't a reference of its relation (a URL, `blocks://1` under a `medias` path) is no longer taken for an id: it is written `null` when the handler can't prepare it, read as is, and not synced. 1.x wrote `medias://https://…`, and synced a reference to the relation named in it.
- Values written to a reference path are turned into references when the model is saved, not when they are assigned: until then, the raw attribute keeps the reference stored before. A model saved without events (`saveQuietly()`) keeps them pending.
- Requires Laravel 12+ ([decision 0001](docs/decisions/0001-supported-versions.md)).
- Requires only `illuminate/console`, `contracts`, `database`, `pagination` and `support`. `folklore/laravel-mediatheque`, `folklore/laravel-image`, `folklore/laravel-locale`, `cviebrock/eloquent-sluggable`, `laravel/fortify`, `guzzlehttp/guzzle`, `google/apiclient` and `parsecsv/php-parsecsv` are suggested: a site requires those its modules need ([decision 0002](docs/decisions/0002-core-and-modules.md)).
- The medias and pages modules are on `laravel-mediatheque` 2 and `laravel-image` 2 (`^2.0.0-alpha.7` and `^2.0.0-alpha.1`, suggested), instead of their 1.x:
  - `Models\Media` and `Models\MediaFile` extend the mediatheque 2 models. The medias module sets them in `config('mediatheque.models')` unless the site sets its own; the package no longer rebinds the mediatheque's model contracts.
  - The media entities read the mediatheque's contracts. Their 1.x contracts don't change, and `id()` stays the internal id; `Entities\Media::uid()` gives the public one. The metadata entities no longer have `getMetadatas()`.
  - Image sizes are `laravel-image` 2 presets (`config('image.presets')`), not `config('image.sizes')`. `ImageSize` takes a preset name. `Image::setFilters()` is deprecated and only understands a preset name, `width`, `height`, `fit`, `format` and `quality`.
  - `Repositories\Medias::createFromFile()` ingests with `Mediatheque::ingest()`, and `updateFromFile()` replaces the original with `Mediatheque::replaceOriginal()`. Its constructor takes no type factory.
  - `Page`, `Block` and the models of sites use the mediatheque 2's `Folklore\Mediatheque\Concerns\HasMedias`.
  - `JsonDataCast` syncs the media referenced in JSON data with `syncMedias()`, under the `json` handle (`JsonDataCast::MEDIAS_HANDLE`): media attached otherwise are no longer detached, and a reference that isn't a media id is no longer written to the pivot.
- The Panneau 1.x fields and resources (`Panneau\Fields\*`, `Panneau\Resources\*`) are removed, with `folklore/laravel-panneau` 1.x. A Panneau 5 plugin replaces them: its repository adapter in alpha 2, its page fields with the pages module in alpha 3 ([decision 0018](docs/decisions/0018-panneau-plugin-php-only.md)).
- Everything the service provider booted is behind a module, off by default: the medias, pages, users and organisations repositories, the mediatheque model bindings, the `repository` auth provider and the Fortify callbacks, the site manager, the `routeForReactRouter` macro, the `pixel` and `csv` responses and the offset page resolver, `assets:view` and `LocalMiddleware`, `users:create`, Customer.io, Google, the `pubnub` driver and PubSubHubbub. Turn on the modules a site uses in `config/site.php` (`modules`).
- The `Entity` contract no longer extends Panneau 1.x's `ResourceItem`, and the `Entities` repository contract no longer extends Panneau 1.x's `Repository` ([decision 0003](docs/decisions/0003-evolve-in-place.md)). Neither do the `Page`, `Block` and `MediaFile` entity contracts. Code that passes an entity or a repository to Panneau 1.x as one of its contracts no longer type-checks.

### Added

- Repositories run `saveData()` in a database transaction, in `create()` and `update()`: a save that fails after the model's `saving` event rolls back the media its JSON references ingested.
- `make:entity` generates an entity on `ModelEntity` (`@extends ModelEntity<Model>`), and repositories and their contracts with their types (`@extends Entities<Model, Entity>`).
- The base repository implements `QueriesEntities`: `queryEntities(EntitiesQuery)` gives a page of entities with the repository's params as filters, `search`, sorts, and ids and exclusions by entity key; `withGlobalQuery()` returns a scoped copy.
- A `QueryContextResolver` bound in the container scopes every repository (a tenant from the request).
- Repositories find by the model's entity key (`HasEntityKey`), or its key.
- `Folklore\Testing\EntitiesRepositoryContractTests`, a trait that checks that a repository finds the entities it creates by their `id()`.
- The base repository has `TModel` and `TEntity` templates, for `@extends Entities<Model, Entity>`.
- `JsonData::load($models, $attributes)` resolves the references of a collection together: one call to each key's handler, and the relations of unmapped keys eager-loaded. Repositories do it for their results with `withJsonReferences()`, which returns a copy.
- `JsonData::references($model)` lists the references stored in a model's JSON attributes, with their attribute, path and relation, whether they resolve or not.
- `$jsonAttributes` on repositories: the JSON attributes after the first are given as a whole and merged into their stored value.
- `php artisan folklore:json-references:rewrite --from=medias --to=media [--model=…] [--dry-run]` rewrites the references of one key to another, in chunks and without model events.
- Media references: the medias module maps `media` (`media://med_…`, by uid) and `medias` (`medias://12`, by id) to its media model, with `Folklore\Eloquent\MediaReferences`, and writes the key of `site.medias.reference_key` (`media` by default; `medias` for upgraded sites). `MediaReferences` takes media, entities, references, uids, 1.x ids, Panneau 5 values, uploaded files, files and URLs, which it ingests when the owner is saved; `ingestUsing()` and `allowUsing()` plug a tenancy into it.
- `Repositories\Medias::downloadForIngest()`, which downloads a URL with the repository's limits.
- `JsonDataCast` on the registry of keys ([json-data.md](docs/json-data.md)):
  - stored references are `{key}://{identifier}`, where the key is mapped with `JsonData::map()`, or, when it isn't, the name of the relation, as in 1.x;
  - a relation writes its `key` option, else the first key mapped to its related model, else its name; on read, every mapped key of the related model is accepted;
  - values other than references (models, entities, identifiers) are prepared when the model is saved, by the key's handler, which checks that the owner may refer to them (`ReferenceNotAllowed`);
  - the references of a mapped key resolve in one query per key, through its handler (`ModelReferences` by default, or `using`), and are memoized for the raw value;
  - `body.**` matches references at any depth, where only mapped keys are references;
  - `JsonData::enforceMap()` rejects unmapped keys.
- Module switches in `config/site.php` (`site.modules`), with the package's defaults merged. A module that is on throws `ModuleRequirementMissing` when a package it needs isn't installed.
- `Entities\ModelEntity`, an optional typed base for new entities, whose id is the model's entity key.
- `Contracts\Entities\HasEntityKey`, for models whose entity's public id isn't their key (`getEntityKeyName()`, `getEntityKey()`).
- `HasModel`, `ToEntity` and the `Entities` repository contract are generic, with defaults.
- The typed query contract, `QueriesEntities` (`queryEntities(EntitiesQuery)`, `withGlobalQuery()`), with `EntitiesQuery`, `Sort` and `SortDirection`.
- `QueryContextResolver`, the contract of the default query context.
- `JsonData`, the registry of JSON reference keys: `map()`, `enforceMap()`, `keysFor()`, `keyFor()`, `parse()`, `reference()`; `JsonReference`, `JsonReferenceEntry`, and the `ReferenceHandler` contract with `ReferenceContext`. `JsonDataCast` uses them in alpha 1.

### Fixed

- `make:entity` generated an entity and a repository that implemented themselves instead of their contracts, so they didn't load.

[Unreleased]: https://github.com/folkloreinc/laravel-folklore/compare/v2.0.0-alpha.24...v2.x
[2.0.0-alpha.24]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.24
[2.0.0-alpha.23]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.23
[2.0.0-alpha.22]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.22
[2.0.0-alpha.21]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.21
[2.0.0-alpha.20]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.20
[2.0.0-alpha.19]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.19
[2.0.0-alpha.18]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.18
[2.0.0-alpha.17]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.17
[2.0.0-alpha.16]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.16
[2.0.0-alpha.15]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.15
[2.0.0-alpha.14]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.14
[2.0.0-alpha.13]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.13
[2.0.0-alpha.12]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.12
[2.0.0-alpha.11]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.11
[2.0.0-alpha.10]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.10
[2.0.0-alpha.9]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.9
[2.0.0-alpha.8]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.8
[2.0.0-alpha.7]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.7
[2.0.0-alpha.6]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.6
[2.0.0-alpha.5]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.5
[2.0.0-alpha.4]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.4
[2.0.0-alpha.3]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.3
[2.0.0-alpha.2]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.2
[2.0.0-alpha.1]: https://github.com/folkloreinc/laravel-folklore/releases/tag/v2.0.0-alpha.1
