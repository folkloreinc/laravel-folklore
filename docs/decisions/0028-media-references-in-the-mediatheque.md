# 0028: Media references in JSON data live in laravel-mediatheque

- Status: proposed
- Date: 2026-12-03
- Issue: [#220](https://github.com/folkloreinc/laravel-folklore/issues/220)
- Amends: [0008](0008-media-references.md) (where the handler lives)

## Context

[0008](0008-media-references.md) put the media references of JSON data in the medias module of this package: the `media` and `medias` keys, the `MediaReferences` handler (`src/Folklore/Eloquent/MediaReferences.php`), the sync of the referenced media into the mediatheque's usage graph under the `json` handle (`MediaUsagesSync`, through `JsonData::syncUsing()`), and the `Json::media()` node. Since then, JSON data moved to `folklore/laravel-json-data` ([0021](0021-json-data-package.md)), and these classes need only it and `folklore/laravel-mediatheque`: of this package, they use `HasModel`, to unwrap an entity, and the medias repository, for the limits of downloads (`site.medias.download`).

A project that uses `laravel-panneau`, `laravel-mediatheque` and `laravel-json-data` without this package has no media key, handler, node or usage sync for its JSON columns, and has to write them again.

## Decision

- Media references in JSON data live in **`laravel-mediatheque`**, as an optional integration with `laravel-json-data`: its service provider registers it when `laravel-json-data` is installed, and does nothing otherwise. It owns the handler of `media://` and `medias://`, the mapping of the two keys, the `Json::media()` node and the usage sync under the `json` handle. Its settings (the key written, the other key, the accepted forms, the hosts that URLs are downloaded from) are the mediatheque's config, as its imports from a URL already are.
- **This package keeps** the 1.x and alpha names as aliases of the moved classes (`Folklore\Eloquent\MediaReferences`, `Folklore\Eloquent\MediaUsagesSync`), its `site.medias.*` settings, which the medias module passes to the mediatheque's, and the unwrapping of its entities, which it registers with `JsonData::unwrapUsing()` as for any reference.
- No bridge package: the integration is small, and only the mediatheque knows its media, uids and ingestion.
- Until the mediatheque ships the integration in an alpha, the classes stay here unchanged. This package then raises its constraint on `folklore/laravel-mediatheque`, deletes its copies and keeps the aliases, in one pull request.

## Consequences

- `laravel-mediatheque` needs a decision and a pull request of its own that move the classes, link this decision, and add `folklore/laravel-json-data` to its `suggest` and `require-dev`. Its tests take over those of `MediaReferences` and `MediaUsagesSync`.
- The upgrade of a site changes nothing: the keys, the stored references and `site.medias.*` keep their meaning, and the aliases keep the names that a site's code uses (`MediaReferences::ingestUsing()`, `allowUsing()`).
- `Folklore\Support\Data`, the 1.x copy of the path matcher of `laravel-json-data`, is deprecated: it lacks the conditions of the path patterns, and renumbers integer keys. `SeedsData` matches paths with `laravel-json-data`'s public API once it has one (`PathPattern::matching()`, [laravel-json-data#75](https://github.com/folkloreinc/laravel-json-data/pull/75)), with [#246](https://github.com/folkloreinc/laravel-folklore/issues/246).
