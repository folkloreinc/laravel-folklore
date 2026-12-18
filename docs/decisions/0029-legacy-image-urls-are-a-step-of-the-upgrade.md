# 0029: Legacy image URLs are a step of the upgrade

- Status: proposed
- Date: 2026-12-17
- Amends: [0024](0024-legacy-image-size-urls.md) (upgraded sites keep the 1.x URLs of their image sizes)

## Context

[0024](0024-legacy-image-size-urls.md) gave upgraded sites `site.medias.image_urls` set to `legacy`, so that their image sizes keep their 1.x URLs and dimensions through the upgrade. It left the move to presets to a later time, and nothing reported it: once a site was in the legacy mode, `folklore:upgrade --check` said nothing more about its image URLs.

A 1.x URL can't carry what Panneau 5's image editor saves. `laravel-image` serves it with its compatibility filters (`Compat/LegacyFilters`), which resize from the file's path and crop at the center, and its renderer applies a transform only to 2.x URLs. In the legacy mode:

- the crop, the rotation, the flips and the focal point of a media, and those saved for one use of it, are ignored, while the admin lets editors set them;
- `Image::url()` with a transform alone keeps the original's URL;
- a size that crops (a width and a height with `crop`) is cropped at the center.

The pilot, projections.tenk.ca, stayed in the legacy mode after its upgrade, and its editors' crops never reached the site. It moved to presets in [projections.tenk.ca#164](https://github.com/folkloreinc/projections.tenk.ca/pull/164): `Route::image()` beside `Route::imageLegacy()`, one preset per 1.x size, the image fields declared with `Json::media(transform: true)` and read with `Image::fromValue()`, the admin given the saved transform back (a trait of its resources, which the plugin now offers), and the checksums of the files computed.

## Decision

- **The legacy mode is a step of the upgrade, not a final state.** A site in it hasn't finished upgrading until it serves presets with `Route::image()`.
- **The upgrade guide has a recipe**, "Moving to presets" in `docs/upgrade.md`, from the pilot's: the routes, the presets, the transforms of the image fields and how the entities and the admin read them, the setting, the checksums, the tests, and what to plan for the deploy (disk space, rendering, render locks, CDN).
- **`folklore:upgrade --check` reports a site in the legacy mode as to do**, after the upgrade too: the editor's edits are ignored, and the site isn't done until it moves to presets. The finding lists what is left in the code, with its lines: the setting; the legacy image routes when there is no `Route::image()`, and a 1.x route named `image` (`'as' => 'image'` or `->name('image')`), the name of `Route::image()`; the sizes of `image.sizes` that no preset of `image.presets` has the name of (but `original`), or the line of `sizes` when there is no `image.presets`; the calls to `Json::media()` without `transform: true`, but those of a key that names media other than images (`video`, `files`, `subtitles`…) and no image (`cover_file` is listed); and the `new Image()` of `Folklore\Entities\Image`, by its full name or the alias of a `use`, grouped or not, which `Image::fromValue()` replaces. A 1.x route named `image` is looked for in the statement of each `imageLegacy()`, `$router->image()` and `Image::routes()` call (which names its route `image` by default), wherever the site registers it. The checksums, the deploy and the CDN can't be read from the code: the fix names them. That finding replaces the one of `image.sizes` while the site is in the legacy mode.
- **The default stays `presets`**, and **`folklore:upgrade` still sets `legacy` first**, as 0024 says, for a site with no `Route::image()`: switching needs routes, presets, checksums and a plan for the CDN, which the command can't do or decide. Once `legacy` is set, the command leaves it, so running it again changes nothing; only `--check` keeps reporting it.
- **The admin offers no image editor in the legacy mode.** The Panneau plugin sets `panneau.media.transforms` to false ([laravel-panneau#463](https://github.com/folkloreinc/laravel-panneau/pull/463)): the media and image fields have no editor and no crop step, their `crop()` and `ratios()` are ignored, and a transform saved before is dropped on the next save of the item. A field that calls `transforms(true)` keeps its editor. Moving to presets brings the editor back.
- **No Rector rule** for the code it lists:
  - `new Image($model)` to `Image::fromValue($model)` isn't a rename. `fromValue()` returns a nullable `Folklore\Contracts\Entities\Image`, through the model's `toEntity()`, where `new Image()` returns a `Folklore\Entities\Image` always: the entity of the site's own class, or null for a media that isn't an image, would reach code typed for the other, and `fromValue()` only changes something once the field keeps its transform. It is a few lines per site, which `--check` lists.
  - `transform: true` changes what the column stores (`{ "id": "media://…", "transform": {…} }`) and what the admin must send back: each field is a choice, so it is listed, not rewritten.

## Consequences

- A site in the legacy mode keeps a to-do in `folklore:upgrade --check`, which exits with an error, until it moves to presets: the upgrade isn't reported done while the editor's edits are ignored.
- 3.0 removes the legacy mode, with the other 1.x shapes, as 0024 says.
- Until the site moves, its admin has no image editor: none of the edits would reach the site.
- The plugin gives the saved transform back to the editor for every media and image field, of blocks and of every resource, without site code: it decorates laravel-panneau's `MediaValueReader` (5.0.0-alpha.49 or later), which reads an `Image` entity with its transform and `{ "id": <media>, "transform" }` from a `toItem()` or a `resolveUsing()`. The panneau module needs that release.
