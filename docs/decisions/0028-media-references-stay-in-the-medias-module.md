# 0028: Media references in JSON data stay in the medias module

- Status: accepted
- Date: 2026-12-03
- Issue: [#220](https://github.com/folkloreinc/laravel-folklore/issues/220)
- Confirms: [0008](0008-media-references.md), and settles the open question of [0021](0021-json-data-package.md)

## Context

[0008](0008-media-references.md) put the media references of JSON data in the medias module of this package: the `media` and `medias` keys, the `MediaReferences` handler, the sync of the referenced media into the mediatheque's usage graph under the `json` handle (`MediaUsagesSync`, through `JsonData::syncUsing()`), and the `Json::media()` node. Since JSON data moved to `folklore/laravel-json-data` ([0021](0021-json-data-package.md)), these classes need little of this package: `HasModel`, to unwrap an entity, and the medias repository, for the limits of downloads (`site.medias.download`). 0021 left open whether they move to the mediatheque, so that a project gets media references without this package.

## Decision

Media references in JSON data stay in the medias module of this package, as 0008 decided: `MediaReferences`, `MediaUsagesSync`, the `media` and `medias` keys and `Json::media()`.

Considered, and not done:

- Moving them to `laravel-mediatheque`, as an optional integration with `laravel-json-data` that its provider registers when that package is installed.
- A small bridge package between `laravel-json-data` and `laravel-mediatheque`.

Both would serve a project of the stack that runs without this package, and none is planned. This package is where the concerns of resources live, those of pages, users and medias alike; the mediatheque stays about media, and `laravel-json-data` about JSON columns.

## Consequences

- Nothing moves, and `laravel-mediatheque` needs no change: no decision, no integration, no link.
- A project that wants media references in its JSON columns turns on the medias module of this package.
- `Folklore\Support\Data`, the 1.x copy of the path matcher of `laravel-json-data` (no conditions in its path patterns, and a `dot()` that renumbers integer keys), is deprecated, and removed in 3.0. `SeedsData` matches paths with `laravel-json-data`'s public API once it has one (`PathPattern::matching()`, [laravel-json-data#75](https://github.com/folkloreinc/laravel-json-data/pull/75)), with [#246](https://github.com/folkloreinc/laravel-folklore/issues/246).
