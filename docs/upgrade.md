# Upgrading from 1.1

> **Draft.** This guide is filled as 2.0 lands. The steps and the mapping below are the plan ([decisions/0003](decisions/0003-evolve-in-place.md)). `json-data:rewrite-references`, `folklore:upgrade` with its `--check`, and the Rector rules exist ([#123](https://github.com/folkloreinc/laravel-folklore/issues/123)); and so does the conversion of block data into the page's JSON ([decisions/0023](decisions/0023-blocks-in-the-page.md)).

2.0 keeps the 1.x class names and their protected API. What it replaces is deprecated until 3.0, so a site can upgrade first and clean up its code afterwards. Sites usually upgrade when they move to Panneau 5, since the Panneau plugin ships with 2.0.

## Before you start

- The site runs **PHP 8.3+ and Laravel 12+** ([decisions/0001](decisions/0001-supported-versions.md)). Upgrade Laravel first if needed.
- The site requires a tagged 1.1 release (`^1.1`), not `v1.1.x-dev`, and is on the latest one.
- The site moves to `laravel-mediatheque` 2, `laravel-image` 2 and Panneau 5 if it uses the matching modules. Their own upgrade guides come first. In particular, the mediatheque's database is converted before `folklore:upgrade --check` runs: see step 2.
- Back up the database.

## Steps

1. **Require the new version:** `composer require folklore/laravel-folklore:^2.0`, and the packages of the modules the site uses (they are suggested, no longer required). During the pre-releases, require `folklore/laravel-folklore:^2.0@alpha` and `folklore/laravel-json-data:^1.0@alpha` together: a stability flag doesn't apply to the dependencies of a required package, so a site with `minimum-stability: stable` can't install the alphas of `laravel-json-data` otherwise. The site keeps laravel-panneau 1.x until it moves its admin to Panneau 5, but its 1.x admin stops working: 2.0 removes Panneau 1.x's fields, or gives their names to Panneau 5 fields. The admin's code that runs at boot can stop artisan from starting, `--check` included (`package:discover` fails with `Class ... not found`). `PageSlug::setRoutesResolver()` doesn't: while laravel-panneau 1.x is installed, 2.0 keeps it as a method that does nothing. Any other class of 1.x's `Folklore\Panneau\` at boot does: remove that code before running `--check`.
2. **Check the site:** `php artisan folklore:upgrade --check`. It writes nothing, and exits with an error while something is to do. See [What `--check` reports](#what---check-reports). A site with media upgrades the mediatheque first, following its guide: `php artisan mediatheque:upgrade --check`, `php artisan mediatheque:install --upgrade`, `php artisan migrate`, then `php artisan mediatheque:upgrade`. Before that, the media table has no `uid` column, so `--check` can't look up the `media://` references stored in JSON data: it says to upgrade the mediatheque and run it again, and already reports the integer identifiers under `media://` as breaking, since 2.0 reads `media://` by uid.
3. **Run the Rector rules:** they rename what moved and rewrite the 1.x API that code can follow. See [The Rector rules](#the-rector-rules). Then run `folklore:upgrade --check` again: what is left is to do by hand.
4. **Upgrade:** `php artisan folklore:upgrade --dry-run` says what the upgrade changes; `php artisan folklore:upgrade` does it. It turns on the site's modules in `config/site.php`, sets the media reference key that the site stores (`medias://`), and moves the rows of `medias_pivot` that 1.x wrote without a handle for JSON data under the `json` handle. Run it locally, against a copy of the database, and commit `config/site.php`: on a server, the next deploy replaces the file. Then, once that config is deployed, run `php artisan folklore:upgrade --data-only` on each environment's database (`--dry-run` first): it upgrades the data (`medias_pivot`, and the blocks) and leaves `config/site.php` as it is, even where the server's data differs from the copy the config was made on. See [What `folklore:upgrade` does](#what-folkloreupgrade-does). Every module is off by default ([architecture.md](architecture.md#configuration-and-modules)). It runs after the Rector rules: with a mediatheque older than 2.0.0-alpha.11, which has no alias of 1.x's `HasMedias`, a model that still uses it doesn't load, and its rows of `medias_pivot` are left until it does.
5. **Run the site's tests**, and check pages, forms with media, and logins.
6. **Fix the deprecations** at your own pace. They are logged on the `deprecations` channel. `php artisan folklore:upgrade --schemas` converts the 1.x JSON declarations of the models to schemas, where it can: see [Converting the JSON declarations](#converting-the-json-declarations).
7. **Later:** move media references to `media://` with `php artisan json-data:rewrite-references --from=medias --to=media`, once front ends read both.
8. **Move to presets**, if `folklore:upgrade` set `site.medias.image_urls` to `legacy`: until then, the crops and focal points chosen in the admin are ignored, and `--check` reports it as to do. See [Moving to presets](#moving-to-presets).

## What `--check` reports

It reads the site's code as text (`app`, `config`, `routes`, `resources/views`, `bootstrap/app.php` and `bootstrap/providers.php`, or the `--path` given), so it finds the classes that no longer load in 2.0. Whichever paths are given, it also reads the deployment and build files at the site's root for the commands of the modules, run with `artisan` (`php artisan assets:view`, not `npm run assets:view`): `Envoy.blade.php`, `composer.json`, `package.json`, the workflows of `.github/workflows`, `.gitlab-ci.yml`, `deploy*.sh` and `Dockerfile*`. It doesn't read the others, such as `scripts/`, `deploy/`, a `Makefile`, `bitbucket-pipelines.yml` or the files that `.gitlab-ci.yml` includes: search them for `assets:view` and `users:create`. Then it reads the JSON columns of the models from the database: the first 1000 rows of each by default, all of them with `--limit=0`. The models are the classes of those files that look like models (they extend a model, or have casts), and those given with `--model`. Each one is loaded in a child PHP process first: a class that is a fatal error in 2.0, such as a signature that no longer matches its parent's, is reported instead of stopping the check. `--json` prints the report as JSON. Each finding is **breaking** (fix it before upgrading), **to do** (while upgrading), **deprecated** (works until 3.0) or **info**.

| Check | What it finds |
|---|---|
| Modules | The modules the site uses and that are off: the classes of each module, and what the 1.1 service provider did for every site: the `routeForReactRouter` macro and the `csv` and `pixel` responses (unless the site defines them itself), the `repository` auth provider, the Customer.io client and transport, the PubNub driver. The commands that 2.0 registers only with their module, `assets:view` and `users:create`, called from the code or run by the deployment and build files (`php artisan assets:view` in `Envoy.blade.php`): without the module, the build fails |
| Removed modules | The site manager, organisations, PubSubHubbub, the `Contactable` and `LocationType` contracts, Panneau 1.x's fields and resources (not the classes of 2.0's plugin, in the same namespace). Without Panneau 5, the 1.x fields `Blocks`, `Page` and `PageSlug` and the 1.x resource `Medias`, whose names are Panneau 5's in 2.0. The `Contact` and `Person` contracts are kept: the `customerio` module reads a customer's email and phone through `Contact`. As to do: the calls to `PageSlug::setRoutesResolver()`, which does nothing in 2.0 |
| Packages | The packages that 1.1 required and that the site needs without requiring them: the modules' packages, `laravel-locale` for the view composers, Guzzle, `google/apiclient` for the services, and `parsecsv/php-parsecsv` (`^1.3`) for the CSV export of Google Drive: the lines that name the `Drive` service or its contract, or call `loadCsvFromSheetUrl()`, which fails with `Class "ParseCsv\Csv" not found` without it |
| Panneau contracts | Site code that uses `Panneau\Contracts\ResourceItem` or `Repository`, which Folklore's entities and repositories no longer implement, the site's contracts that extend them included, and the `use` statements of them that the Rector set leaves unused |
| JSON references in the code | Models that replace the `JsonDataCast` of their Folklore model with a plain `json` cast, and code that writes `scheme://id` references itself (`'media://'.$id`). As info: code with the key in a variable (`$key.'://'.$id`), which may build URLs, and the `sync()` calls of that code and of the classes that use it or extend it |
| Stored JSON references | For each JSON column, the paths and keys of its references (`data.gallery.* → medias:// (12)`): those of a column without `JsonDataCast` are to declare. In a column with `JsonDataCast`, only the paths that the model declares (`getJsonDataRelations()` or `jsonDataSchema()`, for each row) hold references: the strings that look like references elsewhere, which the cast and `json-data:rewrite-references` leave as they are, are listed as info, with their paths, whether the column declares other paths or none, to declare if they are references, and are left out of the checks below. Keys that aren't mapped, and keys whose identifiers match nothing in the model they map to, such as `media://12` written by id where 2.0 reads `media://` by uid: integers under a key read by another column than the model's key are reported as breaking even when other identifiers of the column match, as `media://12` beside `media://<uid>` after a rewrite that stopped partway, and the other identifiers that match nothing as info, references to deleted rows. For `media://` by id, it advises the rewrite to uids of the [mediatheque's upgrade guide](https://github.com/folkloreinc/laravel-mediatheque/blob/v2.x/docs/upgrade.md#steps) (step 4): `json-data:rewrite-references --from=media --from-column=id --to=media` for the columns that a model casts with `JsonDataCast`, whose declarations it reads, and `mediatheque:upgrade --references=<table>.<column> --reference-key=media` (mediatheque 2.0.0-alpha.19 or later), with the table and column, for the others, which `json-data:rewrite-references` can't read. The `medias://` references stay as they are ([step 7](#steps)): without `--reference-key=media`, `mediatheque:upgrade --references` rewrites them to `media://<uid>` too. `medias://` references without `site.medias.reference_key` set to `medias`. Before the mediatheque is upgraded, its media table has no `uid`: the check says to upgrade it first, and reports integer identifiers under `media://` as breaking without looking them up |
| Block data | The rows of `blocks_pivot` by owner type, and whether `folklore:upgrade` converts them (the pages, and the models that declare blocks, [below](#blocks-of-other-models)); the references to blocks outside the paths it converts; the orphans (no row in `blocks_pivot`, no reference); the references to blocks that don't exist, and the rows of `blocks_pivot` to an owner or a block that doesn't exist; the blocks shared by several records, by the references (breaking: the conversion would copy them) or by the pivot; the blocks that the conversion reaches whose data has an `id`, a `type` or a `handle` that differs from their row's, with the key the conversion keeps each value under (to do), and the blocks converted by an earlier alpha whose object lost such a value, which is still in `blocks` (to do: copy it into the object under that key before dropping `blocks`); the deepest nesting of each path against the depth of its set; the types without a class in their set, and the keys stored for each type; the other tables whose morph type is a block (the morph alias of `Folklore\Models\Block`, a subclass of it, or a model whose table is `blocks`), and, to check by hand, the rows of other tables whose morph type is no model of the morph map and no class (a block model the site removed) and whose morph id is the id of a block. As info, when `blocks` and `blocks_pivot` can be dropped |
| Medias | `Folklore\Mediatheque\Support\Traits\HasMedias`: deprecated where the installed mediatheque keeps it as an alias (2.0.0-alpha.11 and later), breaking otherwise. Image sizes that would change URL, with no `Route::image()` to serve them (to do: `site.medias.image_urls`). A site with `site.medias.image_urls` set to `legacy` (to do, after the upgrade too: [Moving to presets](#moving-to-presets)), with what is left: the legacy image routes without `Route::image()`, a 1.x route named `image`, the sizes of `image.sizes` without a preset of that name, the `Json::media()` without `transform: true`, and the `new Image()` of Folklore's `Image`. `image.sizes` filters, outside the legacy mode, `new ImageSize()` with filters (not with the name of a size, as `$size['id']`), `setFilters()` in the files that name Folklore's `Image` and in the views, `getMetadatas()`, `new Medias($typeFactory)`. `MediaResource` with `site.medias.resource` set to `canonical`, and its subclasses that override `toArray($request)` without types, call the entity through the resource (not through `entity()`), or call `parent::toArray()` with something else than the request |
| JSON declarations | The models that declare their JSON data with `getJsonDataRelations()` or `getJsonDataColumnExtract()`: those that `folklore:upgrade --schemas` converts, with the TODOs it writes, and those it leaves, with why. As info, how many convert. The repositories that declare `$jsonAttributeFillable`, which keeps the 1.x fill, and, as info, those of converted models that don't, which fill them with `JsonData::fill()` |
| Deprecated API | `JsonDataCast::macro()`, `$jsonAttributeName`, `setGlobalQuery()` |

## What `folklore:upgrade` does

It reads the site as `--check` does (`--path`, `--model`, `--limit`), says what it changes, and changes it. `--dry-run` writes nothing, and says what it would leave to you. In production, it asks first (`--force` doesn't). It can run again: what is done is left as it is. When the configuration is cached, run `php artisan config:cache` again after it. `--data-only` does only the data, `medias_pivot` and the blocks below, without reading or writing `config/site.php`: it is the run for each environment's database (step 4). It combines with `--dry-run`, not with `--check` or `--schemas`.

- **`config/site.php`:** turns on each module the site uses, as `--check` finds them, unless it is on. A module whose packages are missing stays off, since the site wouldn't boot: require them, and run it again. Sets `medias.reference_key` to `medias` when the JSON columns store `medias://` references: it reads every row for it, whatever `--limit` says, and stops reading a column at its first `medias://` reference. A row that can't be read (its model's declarations throw) is skipped: when no `medias://` reference is found, the plan lists those rows, by column, with the error, and leaves the key to set by hand if they hold any. Sets `medias.image_urls` to `legacy` when the site uses the medias module and serves its images at 1.x URLs only (no `Route::image()`): a step, which the site leaves when it [moves to presets](#moving-to-presets). It edits the site's file in place, keeping its comments and layout, and starts from the package's `config/site.php` when the site has none. A value that isn't a literal (`'medias' => env('FOLKLORE_MEDIAS', false)`), or a key under a value that isn't an array literal (`'modules' => $modules`), is the site's: the command leaves it, and says what to set. `medias.resource` is `legacy` by default, so the command leaves it.
- **`medias_pivot`:** 1.x synced the media of JSON references to the mediatheque's pivot without a handle, and 2.0 syncs them under the `json` handle. For each row of the models whose JSON data 2.0 syncs to media (cast with `JsonDataCast`, with laravel-mediatheque 2's `HasMedias`, and a `medias` relation declared in `getJsonDataRelations()` or a schema, without its own `sync`), the command syncs the media that the row's JSON references under the `json` handle, then removes the rows without a handle of those media. A media attached without a handle by other code stays, and so do the rows of a model that replaces the cast with a plain `json` cast, which its own code syncs. The pages module's `Page` and `Block` are read too when the site uses the module.
- **Blocks** (with the pages module on, or models that declare blocks): each `block://` or `blocks://` reference of the blocks of the pages (`data.blocks`) and of the models that declare blocks ([Blocks of other models](#blocks-of-other-models)), at every level, becomes the block's object, from its row of `blocks`: its id as a string, its `type`, its `handle` and its data. An `id`, a `type` or a `handle` in the data that differs from the row's (the id of an embedded video, a handle other than the row's) is kept under `legacy_id`, `legacy_type` or `legacy_handle`, or with a suffix (`legacy_id_2`, …) when the data already has that key, rather than replaced: `--check` and `--dry-run` list these blocks, by id, with the key of each value; declare it in the `blockSchema()` of the type, and read it where the site read the data's own value. A value equal to the row's, or empty, is dropped ([decisions/0023](decisions/0023-blocks-in-the-page.md), [0026](decisions/0026-blocks-in-other-models.md)). A page's `parent://` references become `page://`. Soft-deleted records are converted too. Then the relations of each record are synced, so the media of its blocks are the record's, under the `json` handle. A reference to a block that doesn't exist is left out. `--dry-run` counts by model and by path: the records, the blocks, the missing references, and the rows of `blocks_pivot` that stay, by owner type. A block referenced more than once would be copied into each record: the command reports it and doesn't convert the blocks, unless it is given `--copy-shared-blocks`. It writes the rows without model events, then syncs them. Keep `blocks` and `blocks_pivot` until every model is converted on every database: `folklore:upgrade --check` says when they can be dropped.

## The Rector rules

The site requires Rector (`composer require --dev rector/rector`) and adds the set to its `rector.php`:

```php
use Folklore\Rector\FolkloreSetList;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/app', __DIR__.'/config', __DIR__.'/routes', __DIR__.'/database'])
    ->withSets([FolkloreSetList::UPGRADE_2_0]);
```

Run `vendor/bin/rector process --dry-run` to see the changes, then without `--dry-run`. Rector writes the new names fully qualified (`\Folklore\JsonData\JsonData::map()`, `implements \Folklore\Contracts\Entities\Entity`) and leaves the old `use` statements, now unused; `--check` reports those of the Panneau contracts until they are removed. Remove them by hand, or with Pint on the files Rector changed, with only its rule of unused imports: a whole preset would restyle the files of a site that isn't formatted with Pint.

```bash
echo '{"preset": "empty", "rules": {"no_unused_imports": true}}' > pint-imports.json
vendor/bin/pint --dirty --config=pint-imports.json && rm pint-imports.json
```

`--dirty` formats the files that git sees as changed, so run Rector on a clean working tree. `->withImportNames(importShortClasses: false, removeUnusedImports: true)` would import the new names and remove the old imports, but it also imports every fully qualified name of every file Rector reads, not only those of the files the set changes: on a whole site, the upgrade is lost in style changes. The set:

| Rule | 1.1 | 2.0 |
|---|---|---|
| Renames | `Folklore\Mediatheque\Support\Traits\HasMedias` | `Folklore\Mediatheque\Concerns\HasMedias` |
| | `Folklore\Eloquent\JsonData`, `JsonReference`, `JsonReferenceEntry`, `ReferenceContext`, `ReferenceOperation`, `ModelReferences`, `Exceptions\*`, `Folklore\Contracts\Eloquent\ReferenceHandler`, `Folklore\Console\JsonReferencesRewriteCommand` | Their classes in `Folklore\JsonData\` |
| `PanneauContractTypesRector` | `Panneau\Contracts\ResourceItem`, `Panneau\Contracts\Repository` as a parameter, return or property type, in `instanceof`, in the `extends` of an interface or the `implements` of a class (`interface Order extends Entity, ResourceItem`) | `Folklore\Contracts\Entities\Entity`, `Folklore\Contracts\Repositories\Entities`. In `extends` and `implements`, the Panneau contract is removed where Folklore's is already there, through another interface or the parent class. Otherwise `ResourceItem` is replaced by `Entity`, which declares the same `id()`, and `Repository` stays, so `--check` reports it: `Entities` asks for more methods, with other signatures (`create($data)`), which the classes that implement it must have first. In a class or an interface that still implements `Repository`, directly or through its parents, the methods of that contract (`findById()`, `create()`, `update()`…) keep `ResourceItem`, so that they stay compatible with it while laravel-panneau 1.x is installed. `Repository::class` stays: a container binding of it would become a binding of Folklore's contract, so `--check` reports it |
| `JsonAttributeNameRector` | `protected $jsonAttributeName = 'data';` in a repository | `protected $jsonAttributes = ['data'];`. The first one stays next to it, unless the repository is final and doesn't read it: a subclass may read `$this->jsonAttributeName` |
| `MediasRepositoryConstructorRector` | `new Medias($typeFactory)` | `new Medias()` |
| Medias downloaded from a URL from any host: a URL written to a media path, `createFromPath()` with a URL (`SeedsData`) | Downloaded only from the hosts of `site.medias.download.allowed_hosts`, which lists none by default (see below) |
| The media model fills `type`, `name` and `data` | The same on the module's `Models\Media`: the medias repository creates a media without a file, such as a remote media whose source is a URL, with its `type` (`create(['type' => 'audio', ...])`). A media created from a file has the type the mediatheque detects, and a `type` in its data is ignored. A site's own media model that extends the mediatheque's, which guards every column, lists `type` in its `$fillable` |
| `MediaResourceSubclassRector` | In a subclass of `MediaResource`: `toArray($request)`, `$this->files()`, `$this->resource` | `toArray(Request $request): array`, `$this->entity()->files()`, `$this->entity()`. Writes of `$this->resource` (`=`, `??=`, references, `isset()`, `unset()`) stay |

The rest of "What changes" isn't mechanical (image sizes as presets, `getMetadatas()`, `JsonDataCast::macro()`, `setGlobalQuery()`, which mutates where `withGlobalQuery()` returns a copy): `--check` lists it.

## What changes

### Dependencies and modules

| 1.1 | 2.0 |
|---|---|
| Requires the mediatheque, `laravel-image`, Panneau 1.x, Fortify, Guzzle, `google/apiclient`, `parsecsv` | Requires `illuminate/*` and `folklore/laravel-json-data`; the rest is suggested per module |
| Everything boots | Modules boot when enabled in `config/site.php` |
| `repository` auth provider and Fortify callbacks always registered | Auth module |
| The mediatheque's model contracts rebound by the package | `config('mediatheque.models')` |
| Global paginator page resolver override | Removed: `OffsetPaginator` resolves its own offset |
| Site manager, organisations (and the `roles` table), PubSubHubbub, the `Contactable` and `LocationType` contracts | Removed |

### API

| 1.1 | 2.0 | Until 3.0 |
|---|---|---|
| `Entity extends Panneau\Contracts\ResourceItem` | `Entity` on its own | — (breaking) |
| `Entities extends Panneau\Contracts\Repository` | `Entities` on its own | — (breaking) |
| `get($params, $page, $count)` | Typed query | Kept |
| `setGlobalQuery()` | `withGlobalQuery()`, default resolver | Kept |
| `findById()`, `update()`, `destroy()`, `valueById()` ignore the global query | They apply it, without the default params ([decisions/0017](decisions/0017-finds-apply-the-query-context.md)) | — (breaking) |
| `findById()` by `id` | By the model's entity key (`HasEntityKey`), or its key | — |
| `$jsonAttributeName` | `$jsonAttributes` | Kept, deprecated |
| `Folklore\Eloquent\JsonData` and the other JSON data classes | Their classes in `folklore/laravel-json-data` (`Folklore\JsonData\`) | Aliased, deprecated |
| `JsonDataCast::macro(...)`, `get`/`set`/`before_set` options | Reference handlers | Kept, deprecated |
| `lazy` | `withJsonReferences()` | Kept, deprecated |
| Panneau 1.x fields and resources | Panneau 5 plugin | Removed |
| `blocks_pivot` | Blocks in the page's JSON | Converted by `folklore:upgrade` |

### Panneau 5

The resources of Panneau 5 point to the site's repository contracts, which the panneau module adapts (`site.modules.panneau`, [architecture.md](architecture.md#repository-adapter)). Before moving a resource:

- **`order` is a list of pairs.** The adapter's lists go through the typed query, whose sorts reach `buildQueryFromParams()` as `'order' => [['title', 'asc'], ['published_at', 'desc']]`. The base repository reads it, but a repository that reads `$params['order']` itself as a column, or as one `[column, direction]` pair (`orderBy($params['order'][0], $params['order'][1])`), doesn't sort, or fails: read the pairs, or leave `order` to the base repository.
- **The scope is the repository's params.** `scope()` returns params that the repository's `buildQueryFromParams()` reads (a `queryColumns` entry). The adapter doesn't write them on create: the resource sets the values in `creating()`.
- **Search is opt-in.** A repository that reads `$params['search']` implements `Contracts\Repositories\SearchesEntities`; the others get no search in Panneau. A repository whose `buildQueryFromParams()` returns `Model::search($term)` (Laravel Scout) can't be queried with the typed query as it is: set `protected $searchesWithScout = true;` on it (its model uses `Searchable`), and the typed query searches through the engine, then applies the other params in the database; set `$searchKeysLimit` to the engine's maximum hits if it isn't 1000. Then implement `SearchesEntities`. `get()`, and so the site's public search, don't change.
- **Unique slugs** need the `Repositories\Concerns\ChecksSlugs` trait on the repository.
- **Duplicate comes back once a resource opts in.** Panneau 5 shows the duplicate of an item only on the resources that return a `duplication()`, whose repository copies its entities: the `Repositories\Concerns\DuplicatesEntities` trait and the `Contracts\Repositories\DuplicatesEntities` contract, which the pages repository has ([architecture.md](architecture.md#repository-adapter), [decisions/0027](decisions/0027-duplicating-entities.md)). A 1.x list with a duplicate button opts in this way; the copy of a page has its blocks (with new ids), its media and free slugs, and isn't published. List in `relations()` the relations the copy needs, such as `medias` for media attached outside the JSON data, and change the copy in the resource's `duplicating()` or the repository's `prepareDuplicate()`.
- `Testing\PanneauRepositoryContractTests` checks each repository through the adapter.

The page fields of 1.x have Panneau 5 equivalents in `Folklore\Panneau\Fields` ([architecture.md](architecture.md#page-fields), [decisions/0022](decisions/0022-page-fields.md)):

| 1.x | 2.0 |
|-----|-----|
| The block types of the `blocks` resource (`$types`, `ResourceType` classes) | Panneau `BlockType`s, registered once with `BlockTypes::register()` |
| `Blocks::make('blocks')` | The same, a `repeater` of the registry's types |
| `->withoutType(StackBlock::class)` | `->exceptTypes('stack')`, by id; `onlyTypes()` keeps some |
| `->maxDepth(2)`, `BlockWithBlocks` | `->maxDepth(2)`, levels counted from the field that sets it, as in 1.x; 3 levels from the outermost field when no field sets one |
| `->withoutNesting()` | `->maxDepth(1)` |
| `->withPlacements([...])` | A subclass of `Blocks` that adds the field to each type in `blockTypes()` ([architecture.md](architecture.md#page-fields)) |
| `Page::make('section')->withTypes(['section'])` | `Page::make('section')->resource(SectionsResource::class)`, a pages resource whose `scope()` is `['type' => ['section']]` |
| `->withQuery([...])` on `Page` and `Pages` | The related resource's `scope()` |
| `Pages::make('pages')` (`items-resource`) | `Pages::make('pages')`, a multiple relation |
| `PageSlugLocalized::make('slug')` | `PageSlug::make('slug')`, localized by default |
| `PageSlug::setRoutesResolver(...)` | `site.pages.routes`, with the names of the site's routes without their locale: `page` names `fr.page`, or the route `page` when the site's routes of pages aren't localized. `url()` on the field for other routes. While laravel-panneau 1.x is installed, the method is kept so that the site boots, but does nothing; Panneau 5's `PageSlug` doesn't have it: remove the call |
| `->isDisabled()` on the home page's slug | Disabled for the page whose `handle` is `home` |
| Slugs not checked (`'unique' => false` in the model's `sluggable()`) | `PageSlug` is unique, across the types of pages; `notUnique()` turns it off |

Blocks are stored in the page's JSON ([Pages and blocks](#pages-and-blocks)): the field gives each block its id, and the pages repository gives one to a new block. The pages repository now implements `ChecksSlugs`: a site's subclass of it with its own `slugExists()` must match that contract. Media inside blocks aren't media references yet ([folkloreinc/laravel-panneau#117](https://github.com/folkloreinc/laravel-panneau/issues/117)).

#### The standard resources

The panneau module gives the resources that almost every site has ([decisions/0025](decisions/0025-standard-resources.md)): `Folklore\Panneau\Resources\Pages`, `Users` and `Medias`, with `laravel-panneau` 5.0.0-alpha.14 or later. Make the site's resources extend them, and remove what they already do:

```php
namespace App\Panneau\Resources;

class Pages extends \Folklore\Panneau\Resources\Pages {}
class Users extends \Folklore\Panneau\Resources\Users {}
class Medias extends \Folklore\Panneau\Resources\Medias {}
```

| The site's own code | The standard resources |
|---|---|
| The fields of pages, read with `resolveUsing()`, and the order of the form in `layout()` | `fields()` and the field methods (`titleField()`…); a field of the site goes in with `insertAfter()`, and lands there in the form |
| `Layout\Publication` and the `published` switch | `publishedField()`, at the bottom of the form (`publicationFields()`) |
| A repository concern that keeps the other locales on save | `Pages::updating()` |
| A repository concern that sorts `title` by `data->title->fr` | The pages repository sorts `title` in the current locale; `$orderColumns` maps the site's own names |
| `search` in the pages repository's `buildQueryFromParams()` | The pages repository searches the titles in every locale (`SearchesEntities`) |
| The users' fields, a unique email, a password field | `Users`, whose password the users repository hashes |
| A `MediathequeResource` with the largest `maxSize()` of its types | `Medias`; override `mediaTypes()` |
| The labels in the site's translations | `folklore::panneau.*`, in French and English |
| Block types registered with `BlockTypes::register()`, and their entities | The standard types of `Folklore\Entities\Blocks`, extended by the site's classes in `site.blocks.types`, which give their fields to the admin; keep `register()` for the site's other types |
| Policies on a `role` column | `DefaultRoles::ROLES`, `UserRoleStore` and the policies of `Folklore\Panneau\Policies`, on the roles module of `laravel-panneau` |

`php artisan folklore:install --dry-run` lists what the site lacks, and the site's classes that don't extend the package's yet, which it never rewrites; without `--dry-run`, it writes the missing classes and wires them (`site.repositories`, `site.blocks.types`, `Panneau::resources()`).

It installs the seven standard block types (`text`, `heading`, `image`, `gallery`, `quote`, `button` and `embed`) with the pages resource, and has no option to choose them: remove from `App\Entities\Blocks` and from `site.blocks.types` the ones the site doesn't offer, so that its editors don't get types they never had. A type the site already set in `site.blocks.types` is left as it is, without `--force`.

The standard resources need the `pages` table (pages module) and the `role` column of `users` (Users resource and roles). Neither 1.1 nor 2.0 loads the package's migrations, they are only published (`php artisan vendor:publish --tag=migrations`): a site that never published them may have neither, and the admin then fails on the missing table or column. `folklore:install` and `folklore:upgrade --check` don't report it, because the site never had that schema. If it is missing, publish the migrations and keep `2020_01_01_000000_add_role_to_users.php` and `2021_01_01_000000_create_pages_table.php` (not the `blocks` ones: 2.0 keeps blocks in the JSON of the page), or copy those two from the package's `src/migrations`, then run `php artisan migrate`. A site whose database already has the table or the column wraps the migration in `Schema::hasTable()` or `Schema::hasColumn()`, so that it leaves them as they are.

A page's data stored by a site's block types with the same ids (`text`, `image`…) is read by the standard types when their properties match: compare their `blockSchema()` with the site's before replacing them, and keep the site's own subclass for the properties it adds.

The crop chosen in the admin for an image of a block is kept by the standard image and gallery blocks. A site's own image block keeps it once its schema declares `Json::media(transform: true)` and it reads the image with `Folklore\Entities\Image::fromValue()`, which renders the crop in the image's URL and sizes ([json-data.md](json-data.md#media-references-with-their-edits)). Its stored `media://` references need no conversion.

#### The users of the admin

A site on the `repository` user provider turns on Panneau's `panneau` auth mode (its login, password reset, account page and invitations, and `php artisan panneau:user`) with `folklore/laravel-panneau` 5.0.0-alpha.40 or later: the panneau module sets the `UserStore` and the Fortify actions of `panneau.auth` for its users ([architecture.md](architecture.md#users-of-the-admin)). Remove from the site:

- its own Fortify actions in `panneau.auth.*_using` that only save the name, the email or the password through the users repository, and its own `panneau.auth.user_store`, unless they do more than the plugin's;
- the `panneau.auth.*_using` keys set to Panneau's default classes (`Panneau\Auth\CreateNewUser`…), which fail on entities: the module replaces them, and leaving them changes nothing.

A site whose actions do more (a role on creation, a first and a last name) keeps them: its classes win.

### Medias

| 1.1 | 2.0 |
|---|---|
| `laravel-mediatheque` 1.x, `laravel-image` 1.x | Their 2.x: upgrade them first, with their guides |
| The package rebinds the mediatheque's model contracts | `config('mediatheque.models')`: the medias module sets its models there unless the site sets its own |
| `Folklore\Mediatheque\Support\Traits\HasMedias` on site models | `Folklore\Mediatheque\Concerns\HasMedias` |
| Image sizes from `config('image.sizes')` (filters) | `laravel-image` presets, `config('image.presets')`, or the sizes of `image.sizes` with `site.medias.image_urls` set to `legacy` (see below) |
| An image size's 1.x URL (`photo-filters(large).jpg`), with dimensions from `image.sizes` | The 2.x URL of the preset, which only `Route::image()` serves, with the variant's dimensions; the 1.x URL and dimensions with `site.medias.image_urls` set to `legacy` |
| `new ImageSize($image, $filters, $format)` | `new ImageSize($image, 'preset', $format)`; in the legacy mode, the id of a size of `image.sizes` |
| `Image::setFilters([...])` | Deprecated: a preset name, or `width`, `height`, `fit`, `format`, `quality` |
| `MediaMetadata::getMetadatas()` | Removed: the entities read the mediatheque's `metadata()` |
| `new Medias($typeFactory)` | `new Medias()` |
| The media model fills `type`, `name` and `data` | The same on the module's `Models\Media`: the medias repository creates a media without a file, such as a remote media whose source is a URL, with its `type` (`create(['type' => 'audio', ...])`). A media created from a file has the type the mediatheque detects, and a `type` in its data is ignored. A site's own media model that extends the mediatheque's, which guards every column, lists `type` in its `$fillable` |
| `MediaResource`: the 1.x shape | The 1.x shape by default, on the mediatheque's resource; `site.medias.resource` set to `canonical`, or `->canonical()`, gives the mediatheque's shape (`id` is the uid, `files` by handle), for front ends that moved to it |
| A subclass of `MediaResource` overrides `toArray($request)` and calls the entity through the resource (`$this->files()`) | `toArray(Request $request): array`, and `$this->entity()->files()`: the resource is the mediatheque's model |

**Downloads from a URL need a list of hosts.** 1.x downloaded a URL written to a media path, or given to `createFromPath()`, from any host. 2.0 downloads nothing until `site.medias.download.allowed_hosts` lists the hosts that the site takes medias from, such as its CDN or the storage of a service it imports from: until then, such a URL is written `null` (an `InvalidJsonReference` under `JsonData::enforceMap()`), `createFromPath()` returns `null` and logs a warning, and `url` isn't one of `MediaReferences::acceptedForms()`. A site that relied on downloads from any host sets the list, or `'*'` to allow every host name explicitly ([json-data.md](json-data.md#accepted-forms)):

```php
// config/site.php
'medias' => [
    'download' => [
        'allowed_hosts' => ['cdn.example.com', '*.cloudfront.net'],
    ],
],
```

**The URLs of image sizes change** with `site.medias.image_urls` set to `presets`, the default ([decisions/0024](decisions/0024-legacy-image-size-urls.md)): each size is a `laravel-image` 2 preset, whose 2.x URL only `Route::image()` serves. After `image:upgrade`, a site has `Route::imageLegacy()` alone, which serves 1.x URLs, so its image sizes would change URL to ones that aren't served, and front ends and caches keyed on the 1.x URLs would break. `folklore:upgrade --check` reports it for a site with no `Route::image()`, and `folklore:upgrade` sets `site.medias.image_urls` to `legacy` for it. In the legacy mode, the sizes are those of `image.sizes`, in their order, with the 1.x URL of 1.1 (`-filters(large)`, on `app.image_url`) and the dimensions 1.1 computed from their definition: keep `image.sizes` in `config/image.php` (`image:upgrade` keeps it only when the site's code reads it; put it back from `config/image.php.1x` otherwise). A site that copied 1.1's `ImageSize` into its code can drop its copy.

The legacy mode is a step of the upgrade, not where it ends ([decisions/0029](decisions/0029-legacy-image-urls-are-a-step-of-the-upgrade.md)). A 1.x URL is made from the file's path and can't carry a transform: the crop, the rotation, the flips and the focal point that Panneau's image editor saves, for the media or for one use of it, are ignored, and a size that crops is cropped at the center. `folklore:upgrade --check` reports a site in the legacy mode as to do until it moves to presets, below. Meanwhile, the admin has no image editor: with the panneau module, the media and image fields of a site in the legacy mode have none (`panneau.media.transforms` set to false, laravel-panneau#463), their `crop()` and `ratios()` are ignored, and a transform saved before is dropped on the next save of the item.

#### Moving to presets

A site moves from `site.medias.image_urls` set to `legacy` to presets once it has done the steps below. [projections.tenk.ca#164](https://github.com/folkloreinc/projections.tenk.ca/pull/164) is an example. `folklore:upgrade --check` lists what is left in the code, with its lines; the checksums and the deploy are not in the code.

1. **Routes.** Register `Route::image()` in the image routes file (`routes/images.php`, which laravel-image loads with `image.routes.map`), before `Route::imageLegacy()`, so that the 1.x pattern never sees the 2.x URLs. Keep `Route::imageLegacy()`: pages, shares and caches made before the move keep their 1.x URLs. `Route::image()` is named `image`: rename the 1.x route, which `image:upgrade` names `image` too (`'as' => 'image.legacy'`). Keep both outside the `web` middleware group: a session cookie keeps browsers and CDNs from caching the images.

    ```php
    Route::image();
    Route::imageLegacy('{pattern}', [
        // ...
        'as' => 'image.legacy',
    ]);
    ```

2. **Presets.** Give each size of `image.sizes` a preset of `image.presets`, with its name, so that front ends that pick sizes by name find them, and its dimensions and format. A size that cropped (a `width` and a `height` with `crop`) is `fit: cover`, which crops around the focal point; a size of `maxWidth` or `maxHeight` is `fit: inside`. 1.x ignored the `crop` key of some sizes: check the dimensions of a size it cached before choosing. A front end that falls back to the original needs no `original` preset. Presets never upscale (`image.upscale`): a smaller original gives a smaller image of the same shape. Remove `image.sizes` afterwards, unless the site's code still reads it.

    ```php
    // config/image.php
    'presets' => [
        'thumbnail' => ['width' => 200, 'height' => 200, 'fit' => 'cover', 'format' => 'webp'],
        'large' => ['width' => 1600, 'fit' => 'inside', 'format' => 'webp'],
    ],
    ```

3. **The edits of each use.** Declare the image fields of the models' schemas, and of the blocks' (`blockSchema()`), with `Json::media(transform: true)`: the column then stores the transform that the admin sends with the media (`{ "id": "media://…", "transform": {…} }`), and a field without one stays a reference. In the entities, read them with `Image::fromValue($value)` instead of `new Image($value)`: it takes the media and its transform, and returns null for anything that isn't an image. A field that holds no image (a video, a document) needs neither.
4. **The edits in the admin.** Nothing to do in the site's resources: the plugin reads Folklore's entities in the values of media and image fields (it decorates laravel-panneau's `MediaValueReader`, 5.0.0-alpha.49 or later), so the editor shows the crop that was saved, and saving the item again keeps it. A `toItem()` or a field's `resolveUsing()` can return the `Image` entity, with its transform (`Image::fromValue()`), or the value of `Json::media(transform: true)` as the cast gives it (`{ "id": <media>, "transform" }`), in groups, repeaters and blocks too. A resource that converts these values itself to ids, or to a model without the transform, loses the crop: return the entity instead.
5. **Thumbnails in the admin.** Return a preset from `thumbnailPreset()` in the site's `Medias` resource, which extends `Folklore\Panneau\Resources\Medias`, so that the thumbnails of images are that preset, with the media's crop, rather than signed URLs of a width of 480 pixels.
6. **The setting.** Remove `site.medias.image_urls` from `config/site.php`, or set it to `presets`: image sizes give the 2.x URLs of the presets, and their dimensions, and the admin's image editor comes back.
7. **Checksums.** Run `php artisan mediatheque:upgrade --checksums` on each environment's database. A preset URL carries a version made from the checksum of the media's file: without one, the mediatheque resolves no image, and the size falls back to the original's URL. The files uploaded since the upgrade have one already.
8. **Tests.** Preset URLs contain the uid of the media and the checksum of its file (`/img/_/large.c7f5c3,v-21eda40a/media/med_….webp`), and a transform gives a signed URL, whose signature derives from `APP_KEY`: snapshots of pages or of the API need fixtures with stable uids and checksums.
9. **Deploy.**
    - Disk: each derivative is rendered once and stored under `image.derivatives` (the `public` disk, `derivatives/`, by default), one file per image, preset and crop. The directory must be writable, and kept across deploys.
    - Rendering: each preset of each image is rendered on its first request, with `image.memory_limit` (256M by default) while rendering. Expect a slower first visit of each page, or warm the images up by requesting them.
    - Locks: requests for a derivative that is being rendered wait on a lock of `image.derivatives.lock.store`, the default cache store by default, which every application server must share: `php artisan image:doctor` warns when it can't be.
    - CDN and caches: pages that a CDN (Cloudflare) or browsers cached keep their 1.x URLs, which `Route::imageLegacy()` still serves; the new URLs show as those pages expire, or once the cache is purged. Image responses are cached for a year (`image.delivery.max_age`).

What the first sites taught:

- **Order.** The site's PR comes last. A change that needs the admin (laravel-panneau) and the plugin goes in that order: laravel-panneau's pull request and release first, then laravel-folklore's, whose pull request requires the new laravel-panneau through a temporary `vcs` repository and branch alias until it is released, then the site's. Stacked pull requests: before deleting the head branch of a merged one, retarget the pull request stacked on it, or GitHub closes it.
- **A site's own conversion.** A site of an earlier alpha may have its own code that turns its images into `{ "id", "resource", "transform" }` for the admin (a trait called in its resources' `toItem()`). Since 2.0.0-alpha.24 the plugin does it: remove that code, and return the entities or the cast values as they are (step 4).
- **Local databases.** A copy of the production database made before `mediatheque:upgrade` has media without `uid` or checksums: the admin then shows images with an empty `id` and no URL, and their sizes fall back to the originals. Run `mediatheque:upgrade --force`, then `--checksums`, on the copy before testing the admin or the pages; this is the deploy's step, not a bug of the move.
- **Share images in local.** The site is found by the domain of the request: on a local or worktree host that isn't a site's domain, pages share the default image whatever the site's image is. Give the site that domain in the local copy to check its `og:image`. A crop narrower than the share preset gives a smaller image of the same shape (presets never upscale).
- **CI that fails for no reason of the change.** A security advisory published on a dependency (Guzzle, in December 2026) makes Composer refuse the versions a job pins, on every pull request: raise the lowest accepted version in a pull request of its own, rename the required checks of the branch protection that carry the old versions, and merge it before the others.

### Pages and blocks

Since 2.0.0-alpha.9, the pages module stores a page's blocks in its `data.blocks`, typed by `site.blocks` ([decisions/0023](decisions/0023-blocks-in-the-page.md), [0026](decisions/0026-blocks-in-other-models.md); `site.pages.blocks` up to alpha.17, still read while `site.blocks.types` is empty and deprecated: move its `types` and `depth` to `site.blocks`), and pages refer to pages with the `page` key, mapped to `site.pages.model`.

| 1.x, and 2.0 up to alpha.8 | 2.0 |
|---|---|
| Rows of `blocks`, linked through `blocks_pivot`, and `blocks://12` in `data.blocks` | The blocks' objects in `data.blocks`, each with `id`, `type` and `handle` |
| `$entitiesByType` on the site's `Block` model | `site.blocks.types`: the entity class of each type, which extends `Folklore\Entities\Block` and declares its data (`blockSchema()`) |
| A block entity built from its model (`$this->model->handle`) | Built from its object: `handle()`, `data()`, `blocks()` |
| `parent://12` | `page://12` |
| `Folklore\Models\Page::getJsonDataRelations()` | `jsonDataSchema()`: `title`, `description`, `slug`, `image`, `parent` and `blocks`; a site's page model adds its own properties |
| `Folklore\Models\Page::blocks()`, the pages repository's `Blocks` dependency | Removed |
| `Folklore\Models\Block`, `Folklore\Repositories\Blocks` | Deprecated, kept for the conversion |

Run `folklore:upgrade` once the code is deployed: it converts the stored data. A site's page model that extends the package's adds its keys to the schema:

```php
public function jsonDataSchema(string $attribute): ?ObjectType
{
    $schema = parent::jsonDataSchema($attribute);

    return is_null($schema) ? null : Json::object([
        ...$schema->getProperties(),
        'body' => Json::string()->translatable(),
    ])->additional(false);
}
```

Since 2.0.0-alpha.20, the pages repository reads and writes the model of `site.pages.model`, and fills a page's data from its schema, with `JsonData::fill()` ([#213](https://github.com/folkloreinc/laravel-folklore/issues/213)). It stores the keys of the schema only, and refuses the others once the root is closed. Up to alpha.19, it read and wrote `Folklore\Models\Page` and stored every key that isn't fillable in `data`. Add the keys that the site's pages store to its page model's schema, as above, or declare `protected $jsonAttributeFillable = '*';` in its pages repository to keep the 1.x fill.

### Blocks of other models

A 1.1 site can attach blocks to any model through `blocks_pivot`. Since 2.0.0-alpha.18, their blocks go into the model's JSON as a page's do, with the site's block types ([decisions/0026](decisions/0026-blocks-in-other-models.md)):

1. **Move the types.** The block types are the site's, in `site.blocks`, for the pages and the other models. A site of an earlier alpha moves `site.pages.blocks` there; it is still read while `site.blocks.types` is empty, and `--check` reports it.

   ```php
   // config/site.php
   'blocks' => [
       'types' => [
           'text' => App\Entities\Blocks\Text::class,
           'quote' => App\Entities\Blocks\Quote::class,
           'stack' => App\Entities\Blocks\Stack::class,
       ],
       'depth' => 3,
   ],
   ```

2. **Declare where they go**, in the schema of each model that holds blocks, with `Json::blocks()` at each list, and a list or a map around it for the lists in the items of a list. A model offers all the types unless it restricts them, with the words of the Panneau `Blocks` field. A model of a 1.1 site has no schema yet: give it an open one, with only its lists of blocks, before the conversion. `additional()` keeps the rest of its data as it is, and `folklore:upgrade` finds its blocks there:

   ```php
   use Folklore\JsonData\Contracts\HasJsonDataSchema;
   use Folklore\JsonData\JsonDataCast;

   class Article extends Model implements HasJsonDataSchema
   {
       protected $casts = ['data' => JsonDataCast::class];

       public function jsonDataSchema(string $attribute): ?ObjectType
       {
           return $attribute === 'data' ? Json::object([
               'blocks' => Json::blocks()->onlyTypes('quote', 'stack'),
               'sections' => Json::list(Json::object([
                   'blocks' => Json::blocks()->exceptTypes('stack')->depth(2),
               ])->additional()),
           ])->additional() : null;
       }
   }
   ```

   The restriction is the list's: the blocks of a stack are all the types, unless the stack restricts them in its `blockSchema()` (`$level->blocks()->exceptTypes('stack')`). The admin's field says the same (`Blocks::make('blocks')->onlyTypes('quote', 'stack')`). A schema that can't be read stops `folklore:upgrade` before it writes. The attribute is cast with `JsonDataCast`, which syncs the media of the blocks: with another cast (`array`), the model's blocks are not converted, and `--check` says so. A container type that keeps its blocks under another key than `blocks` (`columns.*.items`) declares them in its `blockSchema()`: the conversion and `--check` follow it there.
3. **Check.** `php artisan folklore:upgrade --check` lists the rows of `blocks_pivot` by owner type, and those of models whose schema declares no blocks: declare them, or accept to lose them. Fix the shared blocks, or plan `--copy-shared-blocks`; a block converted with an earlier alpha and referenced again elsewhere is shared too. Repair the rows of `blocks` whose data can't be read (a JSON encoded twice is read as it is): the records that reference them are left as they are. Where it lists blocks whose data has its own `id`, `type` or `handle`, declare the `legacy_*` key it names in the type's `blockSchema()`. Raise the depth, and add or offer a type, where it says so. A model that isn't in the site's code is given with `--model`.
4. **Convert.** `php artisan folklore:upgrade --dry-run`, compared with a count made by hand, then `php artisan folklore:upgrade`, on every database (with `--data-only` on the environments' databases, as in step 4 of the upgrade). Each record's JSON and its relations are written in one transaction. A run that stopped can be run again: the records already converted whose relations aren't synced are synced, and `--dry-run` counts them. A reference of a block to one of its own parents is left out, and counted apart.
5. **Give ids.** The repository of each model with blocks uses `Folklore\Repositories\Concerns\GivesBlockIds`, as the pages repository does, and its entities read their blocks with `app(BlockRegistry::class)->toEntities(...)`.
6. **Drop the tables** once `folklore:upgrade --check` says that `blocks` and `blocks_pivot` can be dropped, on every database: no `block://` or `blocks://` is left in any JSON attribute of the models, at any key, and no other table links rows to blocks, or may link them through a morph type that can't be resolved. It still lists the orphans and the rows of `blocks_pivot` of owners deleted for good, which are lost with the tables. A block converted by an alpha before 2.0.0-alpha.20 lost the `id`, `type` or `handle` of its data that differed from its row's: `--check` lists them, and the value is in the row's `data` until `blocks` is dropped.

| 1.x, and 2.0 up to alpha.17 | 2.0 |
|---|---|
| `$model->blocks()`, a `morphToMany` through `blocks_pivot` | The blocks' objects in the model's JSON, read with `app(BlockRegistry::class)->toEntities()` |
| `site.pages.blocks.types`, with the pages module | `site.blocks.types`, with or without the pages module |
| `Json::list(app(BlockRegistry::class)->union() ?? Json::any())` | `Json::blocks()`, `Json::blocks()->onlyTypes('quote')->depth(2)` |
| Ids given by the pages repository only, under `blocks` | `GivesBlockIds` in any repository, wherever the type's schema declares blocks |

### JSON data

Stored references don't change. Without `JsonData::enforceMap()`, a key that isn't mapped falls back to the relation of the same name, as in 1.x. See [json-data.md](json-data.md#from-1x).

A site declares nothing new: `getJsonDataRelations()`, `getJsonDataColumnExtract()` and the repositories' `$jsonAttributeFillable` keep working, and are deprecated from the beta on. A model can move one JSON column at a time to a schema (`jsonDataSchema()`, [json-data.md](json-data.md#schemas)), by hand or with `folklore:upgrade --schemas`. Its repository keeps filling it the 1.x way while it declares `$jsonAttributeFillable`, and fills it with `JsonData::fill()` without it.

The media referenced in JSON data are synced to the mediatheque's pivot under the `json` handle. 1.x wrote those rows without a handle, and the first sync leaves them: `folklore:upgrade` removes them, or they stay as usages of their media.

### Converting the JSON declarations

`php artisan folklore:upgrade --schemas` replaces the 1.x declarations of the site's models with `jsonDataSchema()`: a schema that compiles into the same declarations, so that the cast reads, writes and syncs the same data. `--dry-run` says what it would convert, and what it would leave, without writing. It runs after `folklore:upgrade`, with the medias module on: before, `medias://` isn't mapped yet. It reads the models as `--check` does (`--path`, `--model`, `--limit`), and rewrites their files in place, keeping the rest of the file as it is; the class must be the site's, not the vendor's. Run it on a clean working tree, read the schemas, run the site's tests, and commit.

```php
// 1.x
public function getJsonDataRelations($key, $value, $attributes = [])
{
    return [
        'image.*' => 'medias',
        'gallery.*' => 'medias',
        'prizes.*.prize' => ['relation' => 'prizes', 'lazy' => true],
        'source' => ['relation' => 'prizes', 'sync' => false],
        'credits.*.author' => 'authors',
        'uris.*' => ['relation' => 'uris', 'delete' => true],
        'blocks.*.media' => 'medias',
    ];
}

public function getJsonDataColumnExtract($key, $value, $attributes = [])
{
    return ['title.fr' => 'title_fr', 'title.en' => 'title_en'];
}

// After folklore:upgrade --schemas
public function jsonDataSchema(string $attribute): ?ObjectType
{
    return match ($attribute) {
        'data' => Json::object([
            'image' => Json::media()->translatable(),
            'gallery' => Json::list(Json::media()),
            'prizes' => Json::list(Json::object([
                'prize' => Json::reference('prizes')->relation('prizes'),
            ])),
            'source' => Json::reference('prizes'),
            // `authors://` isn't mapped
            'credits' => Json::list(Json::object([
                'author' => Json::relation('authors'),
            ])),
            'uris' => Json::list(Json::relation('uris')->deletesUnreferenced()),
            // No stored row has blocks
            'blocks' => Json::any()->paths([
                '*.media' => Json::media(),
            ]),
            'title' => Json::string()->translatable()->extract('title_{locale}'),
        ])->additional(true),
        default => null,
    };
}
```

- **The root is `additional(true)`**, so the keys that the declarations don't name are kept, as in 1.x. The model implements `HasJsonDataSchema` instead of `HasJsonDataRelations` and `HasJsonDataColumnExtract`, and a schema is written for each attribute cast with `JsonDataCast`: the 1.x methods are called for each of them.
- **References.** A path of the `medias` relation that writes the medias module's key is `Json::media()`; another relation is `Json::reference()` with the key it writes, the first one mapped to its related model, and `relation()`. A relation whose key isn't mapped (`authors://12`) is `Json::relation('authors')`, which writes and resolves it as the 1.x declaration does: through the owner's relation, so only the rows attached to the owner ([decisions/0016](decisions/0016-scope-of-unmapped-keys.md)), until the site maps the key. `sync => false` is a reference without a relation, which isn't synced, and needs a mapped key. `delete` is `deletesUnreferenced()`, on a relation that owns its rows (`HasMany`, `MorphMany`). `lazy` is dropped: `withJsonReferences()` loads references in batches.
- **`*` segments** are a list, a map, or the locales of a translatable node, which the 1.x paths don't say: the stored data decides. Keys that are the site's locales give `translatable()`, lists give `Json::list()`, other keys `Json::map()`. The three compile into the same path, so the choice changes what `JsonData::fill()` and `Json::rules()` do, not what the cast does.
- **`paths()`.** When no stored row decides a `*`, or rows disagree, its references are declared at their 1.x paths under it, `Json::any()->paths(['*.media' => Json::media()])`, without describing the structure in between. So is a property of the root whose paths aren't one tree (`cards.*` and `cards.fr.*`).
- **Columns.** An extracted path is a scalar node with `extract()`, whose type is that of its stored values (a TODO when they don't say); the columns of every locale of a path (`title.fr`, `title.en`), named after the locale, are one translatable node, `extract('title_{locale}')`.
- **A method that builds its array** the same way for every model and attribute, reading no parameter, no `$this` and no `self::`, `static::` or `parent::` (a loop over the locales, `array_merge()` of constants), is converted from what it returns, with a TODO to check that nothing in it depends on the environment. Declarations that declare nothing are removed.

It leaves the declarations that a schema can't give the same behaviour, with a `// TODO(folklore-3)` above them that says why, and `--check` lists them:

| Left as they are | Why |
|---|---|
| A method that reads its parameters, `$this`, `self::`, `static::` or `parent::` | Its schema may change with the model or the attribute: write it by hand |
| `skip`, `get`, `set`, `before_set`, a `sync` callable, a `relation` callable, a `JsonDataCast` macro of the relation | A schema node has no option for them: move them to a handler (`using()`) first |
| `delete` on a relation that doesn't own its rows (`BelongsToMany`, `BelongsTo`) | It deletes the related models themselves; laravel-json-data refuses it since 1.0.0-alpha.5 |
| `sync => false` on a relation whose key isn't mapped | A reference that isn't synced needs a mapped key |
| `**`, a segment such as `*items`, a path that starts with `*`, a property of the root that is a reference or a column and the parent of other paths | No node has that shape. `*items` matches only a key named `*items`: it is usually a typo of `*.items` |
| A class that gets its declarations from a parent class or a trait of the site | Other models may use them: convert each model |

**Repositories.** A repository that declares `$jsonAttributeFillable` keeps filling its model the 1.x way once the model has a schema: every key that isn't fillable is stored, as before. Remove `$jsonAttributeFillable` and `$jsonAttributeExclude` once the schema names every key the repository stores, and it fills with `JsonData::fill()`, which stores the schema's keys only, and refuses the others under `additional(false)`. A repository without `$jsonAttributeFillable` fills a converted model with `JsonData::fill()` at once: a key of its input named as a property of the schema's root goes into the JSON data, where 1.x left it out. `--check` lists those repositories; `protected $jsonAttributeFillable = [];` keeps the 1.x fill.
