# 0012: Other modules: kept, deprecated, removed

- Status: accepted
- Date: 2026-10-19

## Context

1.x ships optional features "just in case", most of them booted whether a site uses them or not, and some with heavy dependencies (`google/apiclient` for Places, `parsecsv` for Drive). Some are used by no active site.

## Decision

Each module is opt-in in `config/site.php`; nothing boots unless enabled.

**Kept:**

- Customer.io: client, mail transport, notification channel;
- Google Maps, Places and Drive. Places is rewritten on Laravel's HTTP client, which drops `google/apiclient`;
- the PubNub broadcaster;
- the view composers and `routeForReactRouter`;
- the `csv` and `pixel` response macros;
- `daemon:restart`;
- `SerializesEntityModel`, with the same payload, so queued jobs survive the upgrade;
- the `Support` concerns.

**Deprecated:** `assets:view` and `LocalMiddleware`, which serve the webpack asset manifest, until Vite helpers replace them.

**Changed:** the global override of the paginator's page resolver is removed. `OffsetPaginator` resolves its own offset. Not done yet: see "State of the code" below.

**Removed** (no active site uses them):

- the site manager;
- organisations, with the unused `roles` table;
- PubSubHubbub;
- the `Contactable` contract, which nothing implements, and Google Places' empty `LocationType` contract (amended on 2026-12-02, [#211](https://github.com/folkloreinc/laravel-folklore/issues/211)).

**Kept, amended on 2026-12-02:** the `Contact` and `Person` contracts, first listed as removed: the `customerio` module reads a customer's email and phone through `Contact`, which `CustomerIo\Customer` extends.

## Consequences

- `google/apiclient` and `parsecsv/php-parsecsv` leave the dependencies (`parsecsv` stays suggested for Drive's CSV export).
- `folklore:upgrade --check` reports a site that uses a removed module; it stays on 1.1 or moves the code into the application.
- The `make:*` generators stay, and are updated for the 2.0 base classes.

## State of the code

What `v2.x` does on 2026-12-02, where it differs from the decision ([#216](https://github.com/folkloreinc/laravel-folklore/issues/216)). Each item stays open on the [roadmap](../roadmap.md) until it lands.

- **The paginator's page resolver** is still overridden, by the `http` module only. It sets `OffsetPaginator::currentPageResolver()`, which is static on Laravel's `AbstractPaginator`, so it replaces the resolver of every paginator: a missing, negative or invalid page resolves to 0, where Laravel resolves it to 1 (`LengthAwarePaginator` still starts at page 1, since it treats a page below 1 as 1). With the `http` module off, Laravel's resolver stays. `tests/Feature/Http/PageResolverTest.php` describes this behaviour; removing the override changes that test.
- **The site manager, organisations, PubSubHubbub, `Contactable` and `LocationType`** are removed ([#211](https://github.com/folkloreinc/laravel-folklore/issues/211), [#221](https://github.com/folkloreinc/laravel-folklore/issues/221)), and `folklore:upgrade --check` reports a site that uses them.
- **The `Contact` and `Person` contracts** are kept (see **Kept, amended** above).
- **Google Places** still uses `google/apiclient`, which stays suggested until Places moves to Laravel's HTTP client.
