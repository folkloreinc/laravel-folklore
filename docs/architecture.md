# Architecture of 2.0

Design of `laravel-folklore` 2.0. Each choice is recorded in [decisions/](decisions/); the 1.x it starts from is in [current-state.md](current-state.md). New class names are settled in [decisions/0014](decisions/0014-names.md); the typed query, the typed base entity and the module namespaces are named with the contracts ([roadmap.md](roadmap.md)). Details marked **Proposed** go beyond the decisions and are open to review.

## Goals

- **The shared foundation of the Folklore Laravel sites**, built on `laravel-mediatheque` 2, `laravel-image` 2 and Panneau 5.
- **A core with no dependency on the other Folklore packages**, that a new project can adopt alone: entities, repositories, the global query context and JSON columns. The JSON columns live in their own package, `folklore/laravel-json-data`, which the core requires and which depends on no other Folklore package ([decisions/0021](decisions/0021-json-data-package.md)).
- **Opt-in modules** in the same package, that cost nothing when they are off.
- **Cheap upgrades:** the sites on 1.1 upgrade without rewriting their repositories and entities. The 1.x API is kept, deprecated, until 3.0.
- **Typed new code**, checked by Larastan at its maximum level, next to the 1.x signatures that sites override.

## Boundaries

| Concern | Owner |
|---|---|
| Entities, repositories, query context | This package, core |
| JSON references, and the schema of JSON columns | `folklore/laravel-json-data`, required by the core ([decisions/0021](decisions/0021-json-data-package.md)). This package adds the entities, the repositories' JSON columns and media references |
| Media storage, ingest, renditions, `media://` references, usage graph | `laravel-mediatheque` 2. This package's medias module adapts it to entities and JSON data |
| Image presets and URLs | `laravel-image` 2, through the medias module |
| Admin UI and its protocol | Panneau 5. This package ships a plugin: a repository adapter and page fields |
| Locales and localized routes | `laravel-locale`. The pages module reads its `locale.locales` when it is installed, and the site's locales (`site.locales`) otherwise |
| Tenancy, users' roles, policies | The application. The package passes a query context and calls handlers the application configures |

## Overview

```text
folklore/laravel-folklore
├── Core (illuminate/* and folklore/laravel-json-data)
│   ├── Contracts: Entity, HasModel, ToEntity, Entities (repository)
│   ├── Entities: optional typed base entity
│   ├── Repositories: Entities base class, typed query, global query context
│   └── Eloquent: the 1.x JSON API on laravel-json-data (cast subclass with macros, 1.x declarations, aliases)
└── Modules (opt-in, in config/site.php)
    ├── medias      → laravel-mediatheque 2, laravel-image 2
    ├── pages       → laravel-mediatheque 2, eloquent-sluggable
    ├── auth        → laravel/fortify
    ├── panneau     → laravel-panneau 5
    ├── http        → response and URL macros, the page resolver of paginators
    ├── assets      → assets:view (deprecated)
    ├── customerio  → the Customer.io client and mail transport
    ├── google      → Google Maps, Places and Drive
    └── pubnub      → the pubnub broadcast driver
```

## Configuration and modules

Modules are turned on in `config/site.php`, which 1.x already uses (`site.medias.download`). The package merges its defaults (`config/site.php` in the package), where every module is off:

```php
'modules' => [
    'medias' => false,        // Medias repository, mediatheque model bindings
    'pages' => false,         // Pages and blocks repositories
    'auth' => false,          // `repository` auth provider, users repository, Fortify callbacks, `users:create`
    'panneau' => false,       // Panneau 5 plugin: the adapter of the repositories
    'http' => false,          // `routeForReactRouter`, `pixel` and `csv` responses, the page resolver of every paginator
    'assets' => false,        // `assets:view`, and LocalMiddleware in the local environment (deprecated)
    'customerio' => false,    // Customer.io client and mail transport, when `services.customerio` is set
    'google' => false,        // Google Maps, Places and Drive
    'pubnub' => false,        // `pubnub` broadcast driver
],
```

- With every module off, the package registers the core ([decisions/0002](decisions/0002-core-and-modules.md)):
  - the repositories of `config('app.repositories')`, then of `config('site.repositories')`;
  - laravel-json-data's service provider, with its `json-data:rewrite-references` and `json-data:sync-references` commands, and its hooks: the 1.x declarations of JSON columns (`getJsonDataRelations()`), the unwrapping of entities into their models (or their ids), and, whenever laravel-mediatheque 2 is installed (its `HasMedias` trait exists), module or not, the sync of JSON references into the mediatheque's usage graph ([json-data.md](json-data.md#syncing-media-references));
  - the binding of laravel-json-data's `LocaleResolver` to `Eloquent\SiteLocaleResolver` (`site.locales`, then laravel-locale's `locale.locales`);
  - the registry of block types, `Pages\BlockRegistry`, a singleton, and the `Json::blocks()` macro of the JSON schema, so that any model declares blocks ([decisions/0026](decisions/0026-blocks-in-other-models.md));
  - `daemon:restart`, `folklore:install` and `folklore:upgrade`, and the publishing of the stubs (`folklore-stubs`);
  - in the local environment, the `make:*` generators and the publishing of the migrations.

  No binding of its own repositories, no reference key, no other macro (`Json::media()` is the medias module's, the response and URL macros the `http` module's), no middleware, auth provider, broadcast driver or global override. `tests/Feature/Modules/CoreRegistrationsTest.php` and `ModulesOffTest.php` check this list.
- A module that is on checks, when the package registers, that the packages it needs are installed (`ServiceProvider::MODULES`), and throws `Exceptions\ModuleRequirementMissing` with the package to require:

  | Module | Needs |
  |---|---|
  | `medias` | `folklore/laravel-mediatheque` 2, `folklore/laravel-image` 2 |
  | `pages` | `folklore/laravel-mediatheque` 2 (its models use `HasMedias`), `cviebrock/eloquent-sluggable` |
  | `auth` | `laravel/fortify` |
  | `panneau` | `folklore/laravel-panneau` 5 (5.0.0-alpha.49 or later) |
  | `pubnub` | `pubnub/pubnub` |

  Google Places still needs `google/apiclient` when it is used, until it moves to Laravel's HTTP client.
- The modules use parts of Laravel that the core doesn't require (HTTP, routing, auth, mail, broadcasting, views, and `Foundation` for the auth module's `User` model): a Laravel application has them.
- For now, the package's service provider registers each module's part. A module gets its own service provider when it gets its namespace, with its alpha.
- The panneau module, the Panneau 5 plugin, has its namespace and its service provider (`Panneau\PanneauServiceProvider`), which the package's registers when the module is on. It has the repository adapter and the page fields, whose `PageSlug` and `Page` fields need the pages module. The Panneau 1.x fields and resources are removed.
- `folklore:upgrade` writes the modules an upgraded site uses into its `config/site.php` ([upgrade.md](upgrade.md#what-folkloreupgrade-does)).

## Entities

- **Contracts keep their 1.x names and methods.** `Entity` (`id(): string`), `HasModel` and `ToEntity` stay, but `Entity` no longer extends Panneau's `ResourceItem` ([decisions/0003](decisions/0003-evolve-in-place.md)).
- **An optional typed base entity** for new code, `Entities\ModelEntity`: built from a model, which it keeps in a readonly property, with `id()` as the model's entity key ([decisions/0015](decisions/0015-entity-key.md)) and `getModel()` for the edges that need a model (Fortify, Sanctum). It is the pilot's prototype, under the same name; the prototype's `id()` read the route key. The 1.x entities don't extend it, so their protected properties (`$model`, `$data`, `$metadata`, `$sizes`, `$files`) keep working.
- `HasEntityKey`, on models, says which column holds the entity's public id, for the models whose public id isn't their key ([decisions/0015](decisions/0015-entity-key.md)).
- `HasModel`, `ToEntity` and the `Entities` repository contract are generic (`HasModel<TModel>`, `ToEntity<TEntity>`, `Entities<TEntity>`), with defaults, so 1.x classes that don't say their types keep passing Larastan.
- `HasTypedEntity`, `to_entity()`, `to_id()` and `SerializesEntityModel` stay, with the same behaviour and payload.
- The `make:entity` and `make:repository` generators produce typed classes on the 2.0 bases.

### Review against the pilot's prototype

The pilot writes its entities and repositories on a prototype of the core, to be replaced by this package ([#56](https://github.com/folkloreinc/laravel-folklore/issues/56)). Reviewed in phase 0:

| Prototype | 2.0 | Swap |
|---|---|---|
| `Contracts\Entities\Entity` (`id(): string`) | Same | Ready |
| `HasModel<TModel>`, `ToEntity<TEntity>` (`toEntity(): Entity`) | Same, generic; `toEntity()` returns `?Entity`, which a model may narrow | Ready |
| `Contracts\Repositories\Entities<TEntity>` with `findById()` only | The 1.x contract, generic: also `get()`, `count()`, `create()`… | Ready for repositories whose methods match its signatures: they extend the base class, which implements them. A repository that declares `create(array $data)` or `update(Model $model, array $data)` doesn't load, since PHP refuses a narrower parameter type: it renames those methods, or keeps the contract's signatures and types them in PHPDoc. The contract stays as it is ([#83](https://github.com/folkloreinc/laravel-folklore/issues/83), closed) |
| `Entities\ModelEntity<TModel>`, `id()` = route key | Same, `id()` = the model's entity key (`HasEntityKey`), or its key | Ready once the pilot's models implement `HasEntityKey` |
| `Repositories\Entities<TModel, TEntity>`: `newModel()`, `newQuery(): Builder`, `toEntity()` | The 1.x base class, not generic; `newQuery()` untyped, entities built by `getEntityFromModel()` | 2.0.0-alpha.1: the base class gets `@template TModel, TEntity` with defaults |
| `findById()` by the model's route key (the public uid) | `findById()` by the model's entity key, or its key ([decisions/0015](decisions/0015-entity-key.md)) | 2.0.0-alpha.1, in the base class; the pilot implements `HasEntityKey` in the trait that gives its models their uid |

### Review against `laravel-mediatheque` 2

- `MediaReference` (`media://` by uid, `medias://` by id, with `SCHEME` and `LEGACY_SCHEME`) fits `MediaReferences`: it parses the values it prepares. `MediaReferences::resolveMany()` resolves the identifiers of its key in one query on the key's column, with the media's files, as `Mediatheque::resolveMany()` does, but without the facade, so that it works under `Mediatheque::fake()` ([#98](https://github.com/folkloreinc/laravel-folklore/issues/98)).
- `JsonData::parse()` is more lenient than `MediaReference::tryParse()`, which checks the uid's format. The handler checks it; the registry only checks the key.
- The usage graph (`HasMedias`, `usages()`) shipped in the mediatheque's 2.0.0-alpha.6. JSON references sync into it with `syncMedias()`, under one handle, `json`, for every JSON column of a model ([json-data.md](json-data.md#syncing-media-references)). Settled in 2.0.0-alpha.1.

## Repositories

`Repositories\Entities` stays the base class, with its protected API ([current-state.md](current-state.md#repositories)).

- The `Entities` contract no longer extends Panneau's `Repository`.
- **A typed query** is added next to `get($params, $page, $count)`: `queryEntities(EntitiesQuery $query): LengthAwarePaginator` (not `query()`, which 1.x repositories may already have), with `withGlobalQuery()`, in the `QueriesEntities` contract. `Repositories\Query\EntitiesQuery` is close to Panneau 5's `ResourceQuery`: filters (the 1.x params), search, sorts (`Sort`, `SortDirection`), `ids`, `except`, page and page size. It maps to the same `buildQueryFromParams()`, so a site's overrides apply to both. A repository that searches through Laravel Scout sets `$searchesWithScout`: the typed query's search then takes the keys of the engine's hits (`searchKeys()`), within `$searchKeysLimit` (1000, the engine's maximum hits), and its params, without `search`, apply in the database to those keys, so filters, sorts, pagination and total stay exact; without a sort, the engine's order of relevance is kept. `get()` doesn't change. The Panneau plugin's adapter is built on it. The base class implements it. The `Entities` contract doesn't extend it, so that a site class that implements `Entities` without the base class keeps loading.
- Existing methods get PHPDoc types, checked by Larastan; their signatures don't change.
- Repositories list their JSON columns (`$jsonAttributes`), not only `data`, and can load the references of a whole result (`withJsonReferences()`) ([json-data.md](json-data.md#repositories)).
- `findById()`, `update()`, `destroy()` and `valueById()` apply the query context, as `get()` does, but not the default params ([decisions/0017](decisions/0017-finds-apply-the-query-context.md)). So do the users repository's `findByEmail()` and the methods of the `repository` auth provider (`retrieveById()`, `retrieveByToken()`, `retrieveByCredentials()`). A resolver that reads the authenticated user gets none while the provider retrieves it for the guard.
- Repositories find by the model's entity key (`HasEntityKey::getEntityKeyName()`), or by its key name when the model doesn't implement the contract ([decisions/0015](decisions/0015-entity-key.md)).
- A repository bound by the package or by `RepositoriesServiceProvider` stays a `bind()`, not a singleton.

### Global query context

([decisions/0004](decisions/0004-global-query-context.md))

```php
$games->setGlobalQuery(['contest' => $contest->id]);          // 1.x: changes this instance
$scoped = $games->withGlobalQuery(['contest' => $contest->id]); // a copy; $games is unchanged

// A default context, applied to every repository without an explicit one
// QueryContextResolver::resolve(Entities $repository): array
$this->app->bind(QueryContextResolver::class, CurrentTenantContext::class);  // resolved for each query
```

The context is merged into the params: for lists, defaults, then the resolver's context, then the global query, then the call's params; for finds, the same without the defaults. `withGlobalQuery()` merges into the repository's global query. Panneau 5's `scope()` maps to `withGlobalQuery()` in the plugin.

## JSON data

`JsonDataCast` keeps its 1.x declaration (`getJsonDataRelations()`) and stored format (`{key}://{identifier}`). 2.0 adds a global registry of reference keys, handlers per key, batch resolution, memoization, a reference listing, a recursive wildcard, a rewrite command and a schema of JSON columns ([decisions 0005 to 0008](decisions/), [0020](decisions/0020-json-schema.md)).

It lives in `folklore/laravel-json-data` since 2.0.0-alpha.4 ([decisions/0021](decisions/0021-json-data-package.md)), which specifies it; [json-data.md](json-data.md) covers what this package adds. The package declares columns only with `jsonDataSchema()`. The 1.x names stay until 3.0: aliases, and a subclass of the cast for the macros. This package keeps the 1.x declarations (`HasJsonDataRelations`, `HasJsonDataColumnExtract`, the macros), the repositories' JSON columns, the media references, and the hooks it registers in the package: the 1.x declarations, entities unwrapped into models, the medias module's sync into the usage graph, and the pages models for the rewrite command.

## Medias module

On `laravel-mediatheque` 2 and `laravel-image` 2 ([decisions/0008](decisions/0008-media-references.md)).

- **Models:** `Models\Media` and `Models\MediaFile` extend the mediatheque's. The module sets them in `config('mediatheque.models')` when the site keeps the mediatheque's defaults; a site with its own models sets them there. The package no longer rebinds the mediatheque's model contracts.
- **Entities:** `Entities\Media`, `Image`, `MediaFile` and the metadata entities read the mediatheque's contracts (`original()`, `files()`, `metadata()`), and keep their 1.x contracts and protected properties. `id()` stays the internal id, which `medias://` references and the 1.x JSON shape use; `uid()` gives the public one.
- **Image sizes** are `laravel-image` 2 presets (`config('image.presets')`): one `ImageSize` per preset, with the variant's URL, dimensions and type (`Image::for($media)->preset(...)->variant()`). An image that `laravel-image` can't render (no dimensions, an unknown preset) falls back to its original's URL. With `site.medias.image_urls` set to `legacy`, for upgraded sites that serve 1.x URLs only (`Route::imageLegacy()`), they are the sizes of 1.1: one per size of `image.sizes`, with its 1.x URL and the dimensions computed from its definition ([decisions/0024](decisions/0024-legacy-image-size-urls.md)). `setFilters()` is deprecated, and only understands a preset name, `width`, `height`, `fit`, `format` and `quality`.
- **Creating media:** `createFromFile` goes through `Mediatheque::ingest()`, `updateFromFile` through `replaceOriginal()`. Their type is the one the mediatheque detects. `create()` makes a media without a file, such as a remote media whose source is a URL, with the `type` it is given: `Models\Media` fills `type`, `name` and `data`, as 1.x's model did. Downloading from a URL, with its host and size limits, stays here until `laravel-mediatheque` imports URLs itself. It downloads nothing until `site.medias.download.allowed_hosts` lists hosts (`'*'` for every host name). The mediatheque's own `mediatheque.ingest.urls.hosts` is a separate setting, for `Source::url()`, which also checks the addresses a host resolves to: there `null` means any public host. Once the download moves to the mediatheque, the package passes its list as `Source::url()`'s `hosts`, so it stays closed by default.
- **JSON references** sync into the mediatheque's `medias_pivot` under the handle `json` ([json-data.md](json-data.md#syncing-media-references)).
- **Reference keys:** the module maps `media` (by uid) and `medias` (by id) to its media model, with `MediaReferences`, and writes the one of `site.medias.reference_key` ([json-data.md](json-data.md#media-references)).
- **JSON:** `Http\Resources\MediaResource` extends the mediatheque's canonical `MediaResource` (its 2.0.0-alpha.10), from an entity or a model. Until 3.0, it gives by default the shape of 1.1 that front ends read (`site.medias.resource` set to `legacy`): the internal `id`, the original's `url`, the entity's `metadata`, an image's `sizes` from the `laravel-image` presets, and `files` as a list with the 1.x handles, the original first. `site.medias.resource` set to `canonical`, or `canonical()`, gives the mediatheque's shape ([#124](https://github.com/folkloreinc/laravel-folklore/issues/124)).

## Pages module

([decisions/0009](decisions/0009-pages-and-blocks.md))

- Blocks are stored in the page's JSON ([decisions/0023](decisions/0023-blocks-in-the-page.md)); `folklore:upgrade` converts existing data. The `Block` model, the `Blocks` repository (bound by the module) and the migrations of the `blocks` and `blocks_pivot` tables stay, deprecated, for the conversion; a site drops the tables once it has converted.
- The `slug_{locale}` columns stay. Route names (`home`, `page`, `page_with_parent`) are configurable, in `site.pages.routes`: `Pages\PageRoutes` gives the URLs of pages from them, for the `Page` entity and the `PageSlug` field. A name is looked up with the locale first, `{locale}.{name}` (`fr.page`), as laravel-locale names localized routes, then without it (`page`), for a site whose routes of pages aren't localized. A site without a `page_with_parent` route serves the pages that have a parent at `page`, since slugs are unique across parents ([decisions/0022](decisions/0022-page-fields.md), [#143](https://github.com/folkloreinc/laravel-folklore/issues/143)).
- Block types map to entity classes in `site.blocks.types` (`Pages\BlockRegistry`). Page types map to entity classes only through the model's `$entitiesByType`, which `HasTypedEntity` reads.

## Auth module

([decisions/0010](decisions/0010-users-and-auth.md)) The `repository` auth driver, the `User` entity with two-factor authentication, and the Fortify callbacks boot only when the module is enabled.

- **Passwords in the users repository.** `Repositories\Users` hashes the `password` it is given, unless it is already a hash of the app's hasher and options (`Hash::isHashed()` and `Hash::verifyConfiguration()`, as Laravel's `hashed` cast does; a hash of another algorithm is hashed), so a form field or a Fortify action that hashes it first doesn't get it hashed twice. An empty password (`null` or `''`, a form's blank field) keeps the current one ([#144](https://github.com/folkloreinc/laravel-folklore/issues/144)).

## Panneau 5 plugin

([decisions/0018](decisions/0018-panneau-plugin-php-only.md), which replaces [0011](decisions/0011-panneau-plugin.md)) An adapter for Panneau's `ResourceRepository` on the typed query, `scope()` on the query context, and the `Page`, `Pages`, `Blocks` and `PageSlug` fields. It ships before the end of Panneau 5's betas.

- **The repository adapter**, below, in the slice "Panneau 5 adapter and media entities" ([#121](https://github.com/folkloreinc/laravel-folklore/issues/121)).
- **The page fields**, below, in the slice "Pages" ([#122](https://github.com/folkloreinc/laravel-folklore/issues/122), [decisions/0022](decisions/0022-page-fields.md)).
- **The standard resources**, below: pages, users and the media library, which sites extend, with the standard block types and the default roles ([#173](https://github.com/folkloreinc/laravel-folklore/issues/173), [decisions/0025](decisions/0025-standard-resources.md)).
- **PHP only.** The fields extend Panneau 5's built-in types: `Page` and `Pages` are relations to the pages resource, `Blocks` a repeater whose types come from the block type registry, and `PageSlug` Panneau's slug, with the URL that the pages module gives.
- **Slug features in Panneau.** A source per locale, a URL computed by the backend and checking that a slug is free are proposed to Panneau's generic `slug` field.
- **Locales.** A site sets the locales of its content once, in `site.locales` (or laravel-locale's `locale.locales`): the schema of its JSON data reads them through the `LocaleResolver` that the package binds ([json-data.md](json-data.md)). The admin edits the locales of Panneau: `panneau.locales`, which a panel of `panneau.panels` may replace with its own. The plugin reads those of the current panel (`Folklore\Panneau\AdminLocales`), for the localized values of the standard resources and the slugs of `PageSlug` ([#219](https://github.com/folkloreinc/laravel-folklore/issues/219)); when Panneau's `Panels` isn't bound, `panneau.locales`. Set `panneau.locales` to the site's locales. When they differ, saving keeps the values of the locales that the admin doesn't edit (`Support\OtherLocales`, [decisions/0025](decisions/0025-standard-resources.md)), and a value in a locale that the site doesn't have is refused where the data is filled from its schema (`JsonData::fill()`, an unknown locale).

### Repository adapter

A Panneau 5 resource returns a repository contract from `repository()`, and the panneau module adapts the repository: it registers `Panneau\EntitiesRepository` on Panneau's `RepositoryAdapters` (as `Panneau::repositoryAdapter()` does) for every repository with the typed query (`QueriesEntities`), and `Panneau\SearchableEntitiesRepository` for those that search (`SearchesEntities`), when Panneau first needs its adapters, so a site's own adapter, registered later, takes precedence. A repository that only implements the 1.x `Entities` contract has no adapter.

```php
final class ArticlesResource extends Resource
{
    public function repository(): string
    {
        return \App\Contracts\Repositories\Articles::class; // a repository on Folklore's base class
    }

    public function itemClass(): string
    {
        return \App\Contracts\Entities\Article::class;
    }

    public function scope(Request $request): array
    {
        return ['workspace' => $request->user()->workspace_id]; // the repository's params
    }

    public function creating(array $values, Request $request): array
    {
        return [...$values, 'workspace_id' => $request->user()->workspace_id]; // the columns
    }

    public function toItem(object $item): array
    {
        return ['title' => $item->title(), 'slug' => $item->slugs()];
    }
}
```

- **Lists** go through `queryEntities()`. The list's filters are the repository's params, which its `buildQueryFromParams()` applies, as the 1.x `get()` does; a range filter is `['from' => …, 'to' => …]`. A filter that names a param of the scope or of the default resolver's context is dropped, since the params of a call take precedence over the context, and so is one that names a param the base repository reads itself (`order`, `order_direction`, `identifier`, `offset`, `offset_paginator`, `search`). Its sorts are the `order` param, a list of `[column, direction]` pairs, which the repository's orderable columns allow; `queryEntities()` then orders by the entity key, so pages are stable. Its ids and exclusions are entity keys.
- **Search is opt-in.** A repository that applies the `search` param to its own fields, or searches through Laravel Scout (`$searchesWithScout`), says so with `Contracts\Repositories\SearchesEntities`: its adapter is Panneau's `Searchable`, and gives it the list's search. The others aren't `Searchable`, so Panneau offers no search for them rather than a search that finds everything.
- **The scope** is the repository's query context: the adapter calls `withGlobalQuery($scope)` for lists, finds, creates and slug checks, on top of the default resolver's context ([decisions/0004](decisions/0004-global-query-context.md)). Its params are the repository's, which aren't always columns (a `queryColumns` alias, a flag), so the adapter doesn't write them on create, unlike Panneau's `EloquentRepository`: the resource sets the values that put the item within the scope in `creating()`. The create and the find that follows run in a transaction of the default connection (`connection()`), and an entity created outside its scope is rolled back with a `LogicException`. Updates and deletes find the entity by its id within the repository's own context: Panneau found it within the scope first, and ids are unique across scopes (a key or a uid). An update or delete of an entity that is gone is a `ModelNotFoundException`, a 404.
- **Items** are the repository's entities, and their public id is their `id()`: the model's entity key (`HasEntityKey`), or its key ([decisions/0015](decisions/0015-entity-key.md)). Entities have no public properties, so the resource serializes them with `toItem()`.
- **The version** is a hash of the attributes of the entity's model as read or last saved (`getRawOriginal()`), for an entity that implements `HasModel`, and null otherwise, which turns off Panneau's `If-Match` check. `updated_at` would keep the same version for two saves in the same second. Creates and updates find the entity again, so the version they return is the one the next update compares, whatever the database does to the stored values (`jsonb`).
- **Unique slugs.** The adapter implements Panneau's `ChecksSlugs` with the repository's `slugExists()` (`Contracts\Repositories\ChecksSlugs`), within the scope. A repository opts in with the `Repositories\Concerns\ChecksSlugs` trait, which looks the slug up in the column named after its field, or `{field}_{locale}` for a localized slug (`slug_fr`, as the pages models have them), deleted entities included, as Panneau's `EloquentRepository` does. It overrides `getSlugColumn()` to look elsewhere, or `newSlugQuery()` to narrow the lookup with the form's values (a page's parent). The trait is opt-in, so that the method doesn't clash with a repository that already has a `slugExists()`. Checking a slug on a repository without it throws a `LogicException`.
- `Testing\PanneauRepositoryContractTests` checks a repository through the adapter: it finds what it creates within the scope, not what is outside it, and the version of a saved item is the one found next.
- **Duplicating is opt-in** ([decisions/0027](decisions/0027-duplicating-entities.md)). The adapter implements Panneau's `Duplicable` with the repository's `duplicateEntity()` (`Contracts\Repositories\DuplicatesEntities`), and finds the copy again within the scope, in one transaction. A repository opts in with the `Repositories\Concerns\DuplicatesEntities` trait, as the pages repository does, and a resource with `duplication()`; a resource that opts in on a repository without it fails when Panneau reads its definition. The copy is the model's `replicate()`, without its key, dates and entity key, with its JSON data as stored, so its references keep their targets and the cast syncs their media to it, its blocks with new ids at every level, the relations of the duplication (the pivot rows of a `BelongsToMany` such as `medias`, the copied children of a `HasMany`), then Panneau's values (the free slugs) through `saveData()`. The repository's `prepareDuplicate()` changes what the copy keeps: a copy of a page isn't published and has no handle.

  ```php
  use Panneau\Resources\Duplication;

  class Pages extends \Folklore\Panneau\Resources\Pages
  {
      public function duplication(): ?Duplication
      {
          // `medias`: the media attached by handle outside the page's data
          return Duplication::make()->relations(['medias']);
      }
  }
  ```

- Not adapted yet: Panneau's `ChunkedQuery` (queued actions) and `Restorable`.

### Page fields

([decisions/0022](decisions/0022-page-fields.md)) `Panneau\Fields\Page`, `Pages`, `Blocks` and `PageSlug` configure Panneau 5's built-in types. A site registers its block types once, in a service provider's `boot()`:

```php
use Folklore\Panneau\BlockTypes;
use Folklore\Panneau\Fields\Blocks;
use Folklore\Panneau\Fields\Page;
use Panneau\Fields\BlockType;

$this->app->make(BlockTypes::class)->register(fn () => [
    BlockType::make('text', __('Text'), [RichText::make('body')->localized()]),
    BlockType::make('section', __('Section'), [Page::make('section')->resource(SectionsResource::class)]),
    BlockType::make('stack', __('Stack'), [Blocks::make('blocks')->exceptTypes('stack')]),
]);
```

```php
final class PagesResource extends Resource
{
    public function repository(): string
    {
        return \Folklore\Contracts\Repositories\Pages::class;
    }

    public function fields(): array
    {
        return [
            Text::make('title')->localized()->resolveUsing(fn (PageContract $page) => ['fr' => $page->title('fr'), 'en' => $page->title('en')]),
            PageSlug::make('slug'),           // localized, from the title, with the page's URL
            Page::make('parent'),             // a relation to the `pages` resource
            Blocks::make('blocks')->maxDepth(2),
        ];
    }
}

final class SectionsResource extends PagesResource // the pages a field offers: the sections
{
    public function scope(Request $request): array
    {
        return ['type' => ['section']];
    }
}
```

- **`Page` and `Pages`** are relations to the `pages` resource (`Page::RESOURCE`), multiple for `Pages`. To offer some types of pages, they relate to a pages resource whose `scope()` has these types: its picker lists them, and Panneau refuses the others when saving. The pages repository reads the `type` param. Their values are the pages' ids; models are turned into their entities, which the related resource's repository gives ids to.
- **`Blocks`** is a `repeater` of typed blocks. Its types are the `BlockTypes` registry's (instances, or closures called in the request, so that labels are translated), or those given to `types()`, narrowed by id with `onlyTypes()` and `exceptTypes()`. A type with a `Blocks` field nests blocks: `maxDepth()` counts levels from the field that sets it, as in 1.x (`maxDepth(1)` nests none), the smallest limit of the nesting applies, `site.blocks.depth` levels from the outermost field (3 by default) when no field sets one, and a type whose blocks would be deeper isn't offered. The blocks of an entity are read from its `blocks()` (`HasBlocks`, or any entity with the method) for a field named `blocks` at the top of the resource, and from block entities, models or arrays. A saved block keeps its id when the item has it where the field is, in a group or a repeater too (`sections.*.blocks`), once in a save.
- **Block ids.** Each block has its `id`. Saved, a block keeps it only if it is one of the item's blocks, at any level, and no other block of the save kept it, so that a block keeps its identity across saves, and a block of another item is never taken over. The pages repository stores blocks in the page's JSON ([decisions/0023](decisions/0023-blocks-in-the-page.md)), where the id is a property of the block's object (`blk_` and a ULID for a new block), not a row.
- **Versions.** The adapter's version hashes the attributes of the entity's model only (`getRawOriginal()`, see the repository adapter above). The blocks of a page are in its data, so the version covers them, at every level: a stale form that only changed a block gets a `412`. Blocks kept elsewhere than in the model's attributes (a relation) are not covered.
- **Relations, media and links inside blocks** are Panneau's: its `ItemSerializer` turns them into references at every level, nested blocks included, with the fields of each block's type (`Blocks::levels()`, on Panneau's single traversal of nested fields), within the scope of the request, in one query per related resource or library for an item or a page of items ([folkloreinc/laravel-panneau#117](https://github.com/folkloreinc/laravel-panneau/issues/117), [#218](https://github.com/folkloreinc/laravel-folklore/issues/218)). `Blocks` gives it the values of the blocks, with their ids. The media that a page's cast resolved with their edits (`{ "id": <media>, "transform" }`, `Json::media(transform: true)`) keep their `transform`: Panneau's `MediaValueReader` reads them, as the plugin's decorator (`Folklore\Panneau\MediaValueReader`) reads Folklore's entities, such as an `Image` with its transform, in the media fields of every resource.
- **`PageSlug`** is a `slug`, localized and from the `title` by default, read from the item's `slug($locale)` in Panneau's locales. Its check gives the page's URL from `Pages\PageRoutes`: `page`, or `page_with_parent` with the slug of the page of the form's `parent` field (`parentField()`, null for pages without a parent), and the prefix in front of the slug. The parent is found through the pages repository, not within the resource's scope: it only gives the URL. It is disabled for the home page (its `handle` is `home`). `url()` replaces the URL, for other routes.
- **Unique slugs.** `PageSlug` is unique by default (`notUnique()` turns it off). The pages repository implements `ChecksSlugs` on its `slug_{locale}` columns, across the types of pages: it leaves the `type` params of the scope out of the lookup. Another resource's repository needs the `Repositories\Concerns\ChecksSlugs` trait.
- **Not covered yet.** A field common to every type of a field (1.x sites' `withPlacements()`) is added by a subclass:

  ```php
  final class PlacedBlocks extends Blocks
  {
      /** @var list<BlockType>|null */
      private ?array $placed = null;

      public function blockTypes(): array
      {
          return $this->placed ??= array_map(fn (BlockType $type): BlockType => (clone $type)->fields([
              Select::make('placement')->options(['content' => __('Content'), 'aside' => __('Aside')])->required(),
              ...$type->getFields(),
          ]), parent::blockTypes());
      }
  }
  ```

  The subclass caches its types in a property of its own. `Blocks` keeps its types in Panneau's `Repeater`, whose `$types` is private: a subclass that reads or writes `$this->types` gets an `Undefined property` error, and the admin answers with a 500.


### Standard resources

([decisions/0025](decisions/0025-standard-resources.md)) `Folklore\Panneau\Resources\Pages`, `Users` and `Medias` are the resources that almost every site has. A site always has its own classes, which extend them, even empty, and registers them with `Panneau::resources()`: nothing is activated by config.

```php
namespace App\Panneau\Resources;

use Folklore\Panneau\Fields\Blocks;
use Panneau\Fields\Field;
use Panneau\Fields\RichText;

class Pages extends \Folklore\Panneau\Resources\Pages
{
    public function fields(): array
    {
        // A field after the description, in the form too
        return static::insertAfter(parent::fields(), 'description', RichText::make('body')->localized()
            ->resolveUsing(static::localized(fn (object $page, string $locale) => $page->body($locale))));
    }

    protected function blocksField(): Field
    {
        return Blocks::make('blocks')->label(__('Blocks'))->exceptTypes('gallery');
    }
}
```

- **Pages**: `title` (required), `slug` (`PageSlug`, editable), `description` (optional), `parent` (`Page`), `blocks` (`Blocks`) and `published`, a switch in the publication at the bottom of the form (`Layout\Publication`, the fields of `publicationFields()`). The form follows `fields()`. The list sorts by `title` and `published` and searches the titles: the pages repository is `SearchesEntities`, and sorts `title` in the current locale through `$orderColumns`. `updating()` keeps the locales that the admin doesn't edit, in the page's data and in its blocks matched by id (`Support\OtherLocales`, on the schema of the page's data).
- **Users**: `name`, `email` (unique in the users' table), `password` (`Password`, hashed by the users repository: `hashed(false)`) and `role` (`Fields\Role`). The list sorts by name and email.
- **Medias**: a `MediathequeResource` of `image`, `video` and `document` (`mediaTypes()`), with its `name`, in a gallery and a table.
- **Overrides.** Each field has its method (`titleField()`, `slugField()`, `descriptionField()`, `parentField()`, `blocksField()`, `publishedField()`; `nameField()`, `emailField()`, `passwordField()`, `roleField()`), and `fields()` lists them. `Resources\Concerns\EditsFields` gives `insertAfter()`, `insertBefore()`, `replaceField()`, `withoutFields()` and `localized()`.
- **Block types.** `Folklore\Entities\Blocks`: `TextBlock`, `HeadingBlock`, `ImageBlock`, `GalleryBlock`, `QuoteBlock`, `ButtonBlock` and `EmbedBlock`, each with its closed schema (`Contracts\Pages\DeclaresBlockSchema`, read by the core's `BlockRegistry`) and its admin fields (`Contracts\Pages\DeclaresBlockFields`). `DeclaresBlockFields` is the panneau module's contract, though it is under `Contracts\Pages`, beside the block entities that implement it: its methods return Panneau's `Field`s and only the module's `BlockTypes` calls them, in a request. The interface names Panneau's types in its PHPDoc only, so the core loads it, and the standard block types, without laravel-panneau. The images of `ImageBlock` and `GalleryBlock` keep the edits chosen in the admin (`Json::media(transform: true)`), which their entities render ([json-data.md](json-data.md#media-references-with-their-edits)). The `BlockTypes` registry offers the types of `site.blocks.types` whose class declares its fields, first, in their order; a type registered under the same id replaces one.
- **Roles.** `Roles\DefaultRoles::ROLES` (`admin`: `*`; `editor`: `pages.*` and `medias.*`) and `Roles\UserRoleStore`, on the users' `role` column, for the roles module of `laravel-panneau`; `Policies\PagePolicy`, `UserPolicy` and `MediaPolicy` are their `ResourcePolicy`s.
- **Labels** in French and English, `folklore::panneau.*`, loaded by the panneau module.
- **`folklore:install`** writes the site's classes from the stubs of `src/stubs/install` (published with `vendor:publish --tag=folklore-stubs`, and read from `stubs/folklore/install` first): the resources, the contracts, entities, models and repositories of pages and users, and the standard block types. It wires them in `config/site.php` (the modules, `pages.model`, `blocks.types`, or the deprecated `pages.blocks` where the site declares its types, and `site.repositories`, which the package binds after `app.repositories`) and in `App\Providers\PanneauServiceProvider` (`Panneau::resources()`, the policies under the roles module), created if missing and added to `bootstrap/providers.php`. It skips the files that exist and the values the site set, and reports the site's classes that don't extend the package's (`--only`, `--dry-run`, `--force`).

### Users of the admin

([#265](https://github.com/folkloreinc/laravel-folklore/issues/265), laravel-panneau [decision 0041](https://github.com/folkloreinc/laravel-panneau/blob/v5.x/docs/decisions/0041-users-that-are-not-eloquent-models.md)) Panneau's `panneau` auth mode logs in, resets passwords, shows the account page, invites users and runs `php artisan panneau:user` on the users of the guard of `panneau.auth.guard`. Its defaults save Eloquent models; the users of the `repository` provider are entities. The plugin gives Panneau what it needs for them, with `folklore/laravel-panneau` 5.0.0-alpha.40 or later:

| Key of `panneau.auth` | The plugin's class | What it does |
|---|---|---|
| `user_store` | `Panneau\Auth\UserStore` | Lists the users of the `Users` repository a page at a time (`get()`, ordered by `id`), deletes them with `destroy()`, and reads `name()` and `email()` of the entities |
| `create_user_using` | `Panneau\Auth\CreateNewUser` | Creates a user through the repository, its address marked verified, as Panneau's default: an invitation unmarks it |
| `reset_password_using` | `Panneau\Auth\ResetUserPassword` | Sets a new password, without the current one: the reset of the app, `panneau:user edit --password`, accepting an invitation |
| `update_profile_using` | `Panneau\Auth\UpdateUserProfileInformation` | Saves the name and the email: the account page, `panneau:user edit --name --email` |
| `update_password_using` | `Panneau\Auth\UpdateUserPassword` | Checks the current password, then sets the new one: the account page |

- **The rules are Panneau's defaults'**, after Fortify's stubs: a name (255 characters at most), an email unique among the users (`findByEmail()`, in the repository's query context), a password that follows `Password::defaults()` and is confirmed. The actions hash the password with the app's hasher, and the repository keeps the hash as it is.
- **The repository is the guard's provider**: the actions save through the user provider of the current panel's guard, so a site's own repository (`auth.providers.*.repository`) saves its users. A provider that isn't a `Users` repository, such as the `eloquent` guard of another panel, is left to Panneau's defaults, which the plugin's classes call.
- **Config.** When the module is on and the guard of `panneau.auth.guard` (the default guard when it is null) uses the `repository` driver, the module sets these five keys once the app has booted: a key that is null or still Panneau's default class gets the plugin's class, and a site's own class wins. With another driver, nothing changes. A site sets nothing for the users of its admin:

  ```php
  // config/auth.php
  'providers' => ['users' => ['driver' => 'repository']],

  // config/panneau.php
  'auth' => [
      'mode' => 'panneau',
      'password_reset' => true,
      'invitations' => true,
  ],
  ```

  A panel of `panneau.panels` whose own guard uses the `repository` driver, when the root's doesn't, sets the five keys in its `auth` section. The release of laravel-panneau that a site has decides: before 5.0.0-alpha.40, which has no `UserStore`, the module sets nothing.
- **The email verification** (`panneau.auth.email_verification`): a new email of the account page is unmarked as verified. Unlike Panneau's default, no link is sent with it: the verification link of Panneau's emails needs its internal classes. The app asks the user to verify their address, and sends the link when they ask for it.
- **Not covered:** two-factor authentication in the `panneau` mode, which still needs Eloquent users in Panneau.

## Other modules

([decisions/0012](decisions/0012-other-modules.md)) Customer.io, Google (Places still on `google/apiclient` until it moves to Laravel's HTTP client), PubNub, the view composers and `routeForReactRouter`, the `csv` and `pixel` macros. `daemon:restart` stays in the core.

- **Removed modules.** The site manager, organisations (with their migrations and the unused `roles` table's), PubSubHubbub, and the `Contactable` and Google Places' `LocationType` contracts, which nothing implements or reads, are removed ([#211](https://github.com/folkloreinc/laravel-folklore/issues/211), [#221](https://github.com/folkloreinc/laravel-folklore/issues/221)); `folklore:upgrade --check` reports a site that uses them. The `Contact` and `Person` contracts are kept: the `customerio` module reads a customer's email and phone through `Contact`. The `role` column of users stays: the Panneau roles and `users:create` use it.
- **The page resolver of paginators.** Decision 0012 removes the global override; it is not removed yet. The `http` module sets `OffsetPaginator::currentPageResolver()`, which is static on Laravel's `AbstractPaginator`: it replaces the resolver of every paginator, not only `OffsetPaginator`'s. It reads the page's parameter (`page` for Laravel's paginators, `offset` for `OffsetPaginator`) and resolves a missing, negative or invalid value to 0, where Laravel resolves it to 1. `LengthAwarePaginator` and `Paginator` still start at page 1, since they treat a page below 1 as 1, and `paginate()` with page 0 reads the first page too. With the `http` module off, Laravel's resolver stays. `tests/Feature/Http/PageResolverTest.php` describes the current behaviour.

## Public API

([#211](https://github.com/folkloreinc/laravel-folklore/issues/211)) Semver covers the public API only: the classes, interfaces, traits and enums below, under `Folklore\`. A class is public when the docs or a stub tell a site to use it, or a site uses it. Every other class carries `@internal`, and so do the methods of a public class that are plumbing (the constructor of `Pages\BlocksType`, the `boot*()` and `register*()` methods of `ServiceProvider`…): a site doesn't call, extend or override them, and they change without notice. The classes that no extension point needs are `final` (`ServiceProvider`, `Pages\BlockRegistry`, `Pages\BlocksType`, `Panneau\BlockTypes`…); the 1.x value objects and plumbing classes are `@internal` now, and become `final` in 3.0. A console command's API is its name and options, not its class; a module's bound service is its contract, not its implementation.

The list of `tests/Unit/PublicApiTest.php` is the reference: it fails when a class under `src/Folklore` is neither in it nor `@internal`. A class that joins or leaves the public API changes both.

- **Core: contracts**: contracts `Contracts\Entities\Entity`, `Contracts\Entities\HasModel`, `Contracts\Entities\ToEntity`, `Contracts\Entities\HasEntityKey`, `Contracts\Repositories\Entities`, `Contracts\Repositories\QueriesEntities`, `Contracts\Repositories\SearchesEntities`, `Contracts\Repositories\QueryContextResolver`, `Contracts\Repositories\ChecksSlugs`, `Contracts\Repositories\DuplicatesEntities`; deprecated until 3.0: `Contracts\Eloquent\HasJsonDataRelations`, `Contracts\Eloquent\HasJsonDataColumnExtract`.
- **Core: entities, repositories, query, JSON data**: `Entities\ModelEntity`, `Repositories\Entities`, `Repositories\Concerns\ChecksSlugs`, `Repositories\Concerns\DuplicatesEntities`, `Repositories\Query\EntitiesQuery`, `Repositories\Query\Sort`, `Repositories\Query\SortDirection`, `Exceptions\ModuleRequirementMissing`; deprecated until 3.0: `Eloquent\JsonDataCast`.
- **Core: service provider, support, testing**: `ServiceProvider`, `Support\RepositoriesServiceProvider`, `Support\OffsetPaginator`, `Support\ShortUuid`, `Support\Concerns\HasTypedEntity`, `Support\Concerns\RegistersBindings`, `Support\Concerns\SerializesEntityModel`, `Support\Concerns\SeedsData`, `Support\Concerns\CommandIsDaemon`, `Support\Concerns\QueriesRelations`, `Support\Concerns\MakesRequests`, `Testing\EntitiesRepositoryContractTests`; deprecated until 3.0: `Support\Concerns\SyncRelations`, `Support\Data` ([decisions/0028](decisions/0028-media-references-stay-in-the-medias-module.md)).
- **Medias module**: contracts `Contracts\Entities\Media`, `Contracts\Entities\Image`, `Contracts\Entities\Video`, `Contracts\Entities\Audio`, `Contracts\Entities\Document`, `Contracts\Entities\MediaFile`, `Contracts\Entities\MediaMetadata`, `Contracts\Entities\ImageMetadata`, `Contracts\Entities\VideoMetadata`, `Contracts\Entities\AudioMetadata`, `Contracts\Entities\DocumentMetadata`, `Entities\MediaMetadata`, `Entities\ImageMetadata`, `Entities\VideoMetadata`, `Entities\AudioMetadata`, `Entities\DocumentMetadata`, `Contracts\Entities\ImageSize`, `Contracts\Repositories\Medias`; classes and traits `Entities\Media`, `Entities\Image`, `Entities\Video`, `Entities\Audio`, `Entities\Document`, `Entities\MediaFile`, `Entities\ImageSize`, `Models\Media`, `Models\MediaFile`, `Repositories\Medias`, `Eloquent\MediaReferences`, `Http\Resources\MediaResource`, `Http\Resources\MediasCollection`; deprecated until 3.0: `Http\Resources\ImageSizeResource`, `Http\Resources\MediaFileResource`, `Http\Resources\MediaMetadataResource`.
- **Pages module**: contracts `Contracts\Entities\Page`, `Contracts\Entities\PageMetadata`, `Contracts\Entities\Pageable`, `Contracts\Entities\Block`, `Contracts\Entities\HasBlocks`, `Contracts\Pages\DeclaresBlockSchema`, `Contracts\Pages\DeclaresBlockFields`, `Contracts\Repositories\Pages`; classes and traits `Entities\Page`, `Entities\PageMetadata`, `Entities\Block`, `Entities\Blocks\TextBlock`, `Entities\Blocks\HeadingBlock`, `Entities\Blocks\ImageBlock`, `Entities\Blocks\GalleryBlock`, `Entities\Blocks\QuoteBlock`, `Entities\Blocks\ButtonBlock`, `Entities\Blocks\EmbedBlock`, `Models\Page`, `Models\Concerns\SluggableWithFallback`, `Repositories\Pages`, `Repositories\Concerns\GivesBlockIds`, `Pages\BlockRegistry`, `Pages\BlocksType`, `Pages\BlockLevel`, `Pages\BlockPaths`, `Pages\PageRoutes`, `Pages\InvalidBlockSchema`; deprecated until 3.0: `Contracts\Repositories\Blocks`, `Models\Block`, `Repositories\Blocks`.
- **Auth module**: contracts `Contracts\Entities\User`, `Contracts\Repositories\Users`; classes and traits `Entities\User`, `Models\User`, `Repositories\Users`.
- **Panneau module (Panneau 5 plugin)**: `Panneau\BlockTypes`, `Panneau\EntitiesRepository`, `Panneau\SearchableEntitiesRepository`, `Panneau\AdminLocales`, `Panneau\Fields\Blocks`, `Panneau\Fields\Page`, `Panneau\Fields\Pages`, `Panneau\Fields\PageSlug`, `Panneau\Fields\Role`, `Panneau\Resources\Pages`, `Panneau\Resources\Users`, `Panneau\Resources\Medias`, `Panneau\Resources\Concerns\EditsFields`, `Panneau\Policies\PagePolicy`, `Panneau\Policies\UserPolicy`, `Panneau\Policies\MediaPolicy`, `Panneau\Roles\DefaultRoles`, `Panneau\Roles\UserRoleStore`, `Panneau\Auth\UserStore`, `Panneau\Auth\CreateNewUser`, `Panneau\Auth\ResetUserPassword`, `Panneau\Auth\UpdateUserProfileInformation`, `Panneau\Auth\UpdateUserPassword`, `Support\OtherLocales`, `Testing\PanneauRepositoryContractTests`.
- **HTTP helpers**: `Http\Resources\Collection`, `Http\Resources\PaginationResource`, `Http\Resources\LocalizedResource`, `Http\Resources\LocalizedWithFallbackResource`.
- **Assets module (deprecated, docs/decisions/0012)**: deprecated until 3.0: `Console\AssetsViewCommand`, `Http\Middleware\LocalMiddleware`.
- **View composers**: `Composers\RoutesComposer`, `Composers\IntlComposer`, `Composers\Concerns\ComposesIntl`.
- **Customer.io module**: contracts `Contracts\Services\CustomerIo`, `Contracts\Services\CustomerIo\Customer`, `Contracts\Services\CustomerIo\Campaign`, `Contracts\Services\CustomerIo\CampaignAction`, `Contracts\Services\CustomerIo\CustomerIdentifiers`, `Contracts\Services\CustomerIo\CustomerObject`, `Contracts\Services\CustomerIo\Delivery`, `Contracts\Services\CustomerIo\DeliveryMessage`, `Contracts\Services\CustomerIo\HasCustomerData`, `Contracts\Services\CustomerIo\HasIdentifier`, `Contracts\Services\CustomerIo\HasSubscriptionPreferences`, `Contracts\Services\CustomerIo\MessageContent`, `Contracts\Services\CustomerIo\Newsletter`, `Contracts\Services\CustomerIo\NewsletterContent`, `Contracts\Services\CustomerIo\SubscriptionPreference`, `Contracts\Services\CustomerIo\TransactionalMessage`, `Contracts\Entities\Contact`, `Contracts\Entities\Person`; classes and traits `Services\CustomerIo\CollectionWithCursor`, `Services\CustomerIo\CustomerObject`, `Services\CustomerIo\Customer`, `Notifications\CustomerIoChannel`, `Notifications\CustomerIoMessage`, `Notifications\CustomerIoObject`, `Notifications\CustomerIoWebhook`.
- **Google module**: contracts `Contracts\Services\Google\Drive`, `Contracts\Services\Google\Maps`, `Contracts\Services\Google\Maps\Position`, `Contracts\Services\Google\Places`, `Contracts\Services\Google\Places\Location`, `Contracts\Services\Google\Places\LocationMetadata`, `Contracts\Services\Google\Places\Region`, `Contracts\Services\Google\Places\Bounds`.
- **Upgrade tooling**: `Rector\FolkloreSetList`.

## Compatibility and deprecations

([decisions/0003](decisions/0003-evolve-in-place.md))

- What 2.0 replaces stays on the same class, marked `@deprecated`, and logs a deprecation on Laravel's `deprecations` channel when it is used.
- The 1.1 test suite runs on `v2.x` as the compatibility suite, except what covers Panneau 1.x and the removed modules.
- `folklore:upgrade --check` lists what a site uses that changed, from its code read as text and its database: modules to turn on, removed modules, packages to require, Panneau contracts, the site's own JSON references, unmapped or mismatched JSON keys, block data to convert, the media API, deprecated API ([upgrade.md](upgrade.md#what---check-reports)). `folklore:upgrade` enables the site's modules, sets the media reference key, and moves the rows of `medias_pivot` that 1.x wrote without a handle under the `json` handle; it converts block data with the pages module.
- Rector rules rename what moved and rewrite the 1.x API that code can follow (`FolkloreSetList::UPGRADE_2_0`, [upgrade.md](upgrade.md#the-rector-rules)). They are in `src/Folklore/Rector`, for the sites that require Rector: the package only requires it for its tests.
- 3.0 removes the deprecated API.

## Testing

- The core's tests run with `illuminate/*` only. Each module's tests run with its dependencies, and check that a module turned on without them throws `ModuleRequirementMissing`.
- Contract tests for the base repository, that sites can run against their own classes, and for a repository through the Panneau adapter (`src/Folklore/Testing`).
- CI runs the conformance kit of the Panneau protocol (`@panneau/protocol`) on a Panneau resource whose repository is a Folklore repository (`testbench.yaml`, `tests/conformance`).
- `JsonDataCast` keeps the 1.1.8 characterization tests, on SQLite, MySQL and PostgreSQL (`jsonb`).

## Package layout

PSR-4, `Folklore\` → `src/Folklore/`. The files stay where 1.x has them: PSR-0 and PSR-4 resolve every 1.x class to the same path, so the switch moves nothing, and fixes made on `v1.1` keep applying to `v2.x`. New code goes into the same tree, next to the 1.x classes it evolves.

```text
src/Folklore/
├── Broadcasters/         the pubnub broadcast driver
├── Composers/            view composers
├── Console/              commands
├── Contracts/            contracts of the core and of the modules
├── Eloquent/             JsonDataCast (subclass with the macros), the 1.x declarations, MediaReferences, the aliases of the classes moved to laravel-json-data (decisions/0021)
├── Entities/             1.x entities, the typed base entity, the standard block types
├── Exceptions/           ModuleRequirementMissing
├── Http/                 1.x HTTP helpers: middleware, resources
├── Models/               1.x models (pages, blocks, medias, users)
├── Notifications/        the Customer.io channel and messages
├── Pages/                the block registry and schema types (core), the routes of pages
├── Panneau/              Panneau 5 plugin
├── Repositories/         Entities base class, typed query, context, the modules' repositories
├── Rector/               the Rector rules of the upgrade from 1.1
├── Routing/              the URL generator mixin of the http module
├── Services/             Customer.io, Google
├── Support/              helpers, concerns
├── Testing/              contract tests for sites
├── Upgrade/              folklore:upgrade and its --check
└── ServiceProvider.php
```

The module namespaces are named with the contracts. 1.x classes that move into a module keep a class alias at their 1.x name until 3.0.

## Dependencies

| Package | 2.0.0 | Alphas (latest: 2.0.0-alpha.22) |
|---|---|---|
| `illuminate/console`, `contracts`, `database`, `pagination`, `support` `^12.69\|^13.30` | Required | Required |
| `folklore/laravel-json-data` ([decisions/0021](decisions/0021-json-data-package.md)) | `^1.0`, required | `^1.0.0-alpha.12` (its `SyncPlan` and `PathPattern`), required since 2.0.0-alpha.4. A site requires it too (`^1.0@alpha`) until it has a stable release |
| `folklore/laravel-mediatheque`, `folklore/laravel-image` | `^2.0`, suggested (medias module) | Suggested: `laravel-mediatheque ^2.0.0-alpha.10`, `laravel-image ^2.0.0-alpha.1`. `laravel-mediatheque` below 2.0.0-alpha.10 conflicts, for its canonical `MediaResource` (below alpha 7 since alpha 2), and `laravel-image` below 2.0.0-alpha.1 |
| `cviebrock/eloquent-sluggable` | Suggested (pages module) | Same |
| `folklore/laravel-locale ^8.1` | Suggested (localized routes, view composers) | Same |
| `laravel/fortify` | Suggested (auth module) | Same |
| `folklore/laravel-panneau` | `^5.0`, suggested (panneau module) | Suggested: `^5.0.0-alpha.49`. 5.0.0-alpha.36 brought the single traversal of nested fields that `Blocks` is built on, and an `ItemSerializer` that turns the relations, media and links inside blocks into references; 5.0.0-alpha.49 the `MediaValueReader` that the plugin decorates, so that the media of blocks and resources keep their transform in the admin. Its pre-releases below 5.0.0-alpha.49 conflict, and CI runs the tests on 5.0.0-alpha.49; 1.x doesn't conflict, though the Panneau 1.x fields are removed |
| `guzzlehttp/guzzle`, `parsecsv/php-parsecsv`, `pubnub/pubnub` | Suggested (services) | Same |
| `google/apiclient` | Removed | Suggested, for Places until it moves to Laravel's HTTP client |
| `laravel/scout` | Suggested (`$searchesWithScout`) | Suggested, `^11.11` |
| `ramsey/uuid` | Suggested (`Support\ShortUuid`) | Same |
| `rector/rector` | Suggested (the Rector rules of the upgrade from 1.1) | Same |

## Supported versions

PHP 8.3+ and Laravel 12+ ([decisions/0001](decisions/0001-supported-versions.md)).
