# 0027: Duplicating entities, a capability of their repositories

- Status: proposed
- Date: 2026-12-01
- Issue: [#156](https://github.com/folkloreinc/laravel-folklore/issues/156)

## Context

laravel-panneau 5 has a built-in `duplicate` item action (folkloreinc/laravel-panneau#142). It is opt-in per resource: `abilities.duplicate` is `true` only when the resource returns what a copy includes from `duplication()` (`Duplication::make()->relations([...])`), its repository implements `Panneau\Contracts\Repositories\Duplicable`, and the policy allows it. Panneau then calls `duplicate($item, $scope, $duplication, $values, $before, $after)`, with a free value for each unique slug in `$values`, and answers a `UniqueConstraintViolationException` with a 409.

The adapter of Folklore repositories (`Folklore\Panneau\EntitiesRepository`, [0018](0018-panneau-plugin-php-only.md)) didn't implement it, so a resource on a Folklore repository couldn't opt in, although many 1.x sites had a duplicate button in their lists. A copy of a Folklore entity has more to it than `replicate()`: its blocks are in its JSON data ([0023](0023-blocks-in-the-page.md), [0026](0026-blocks-in-other-models.md)) and have ids, its media are synced from its JSON references to `medias_pivot` by laravel-json-data and laravel-mediatheque 2, and pages have localized slugs and a publication.

## Decision

### Where it lives

**A capability that a repository declares, like `ChecksSlugs`.** `Contracts\Repositories\DuplicatesEntities` has `duplicateEntity($id, $data, $relations, $before, $after)` and `checkDuplicatedRelations($relations)`, and the `Repositories\Concerns\DuplicatesEntities` trait implements them for a repository that extends the base repository. The pages repository uses it.

The adapter implements Panneau's `Duplicable` for every repository, and gives it to the repository's `duplicateEntity()`. A resource that opts in on a repository without the capability fails with a `LogicException` when Panneau reads its definition (`checkDuplication()`), with the fix in the message, rather than with a copy that misses what the repository doesn't know about. The others are unchanged: nothing is duplicable until a resource returns a `duplication()`.

Considered:

- **In the adapter only**, from the entity's model: the adapter would need the repository's protected methods (`findModelById()`, `saveData()`) and would bypass a repository's own `saveData()`.
- **On the base repository for all**: every repository would gain the method, possibly beside a site's own `duplicate…()`; the opt-in trait keeps the base class as it is, as `ChecksSlugs` does.
- **A separate adapter for duplicable repositories**, as `SearchableEntitiesRepository` is for search: adapters registered by contract would need one class for each combination (searchable and duplicable). `Duplicable` has a check that Panneau runs when it reads the definition, which `Searchable` hasn't, so one adapter can implement it for all.

### What a copy is

The trait copies the entity's model with `replicate()`, in one transaction:

- **Its own attributes**, without its key, its dates and its entity key (`HasEntityKey`), which the model gives again when it is created, as for a new entity. A copy without one is a `LogicException`, rolled back.
- **Its JSON data as stored**, references included: they keep their targets, and the cast syncs their relations for the copy when it is saved. The media of `Json::media()` are synced under the `json` handle, in the order of the data: the copy points to the same media, and no media or file is copied.
- **Its blocks, with new ids**, at every level of every list that `BlockPaths` finds (`BlocksType::withNewIds()`): the copy never shares a block with the original, and editing or deleting the copy never changes the original's.
- **The relations of `$relations`**, the resource's `Duplication::relations()`, read as the model's relations, as Panneau's `EloquentRepository` reads them: the pivot rows of a `BelongsToMany` or `MorphToMany` (such as `medias`, for the media attached by handle outside the JSON data), skipping the rows that the save already synced; the copied children of a `HasOne`, `HasMany`, `MorphOne` or `MorphMany`, with their own relations after a dot (`sections.medias`); nothing for a `BelongsTo`, which is an attribute. Any other relation, or a name that isn't one, fails the check.
- **`$data`**, Panneau's values (the free slugs), written by `saveData()`, as `update()` writes them, so a repository's own `saveData()` and `syncRelations()` apply.

`$before` receives the copy's entity before it is saved, and `$after` once it is saved and its relations are copied. `prepareDuplicate($copy, $source)` is the repository's hook to change what the copy keeps of the entity's state.

The adapter runs the copy and a find of the copy within the resource's scope in a transaction of its connection: a copy outside the scope is rolled back, as a create is. It doesn't write the scope: the copy keeps the original's values, which put it within the scope.

### Pages

- **Not published, no handle.** A copy is a draft, and a handle names one page (`home`): the pages repository's `prepareDuplicate()` sets `published` to false and `handle` to null.
- **The parent, the type and the data are kept**, title included: the resource's `duplicating()` can change them.
- **Slugs.** `PageSlug` is unique, so Panneau passes a free value in each locale (`a-propos-copy`, `about-copy`). The copy's `slug_{locale}` columns are cleared, and made again from them when it is saved, as for a new page. Without slugs in `$data`, as when the repository is called directly, they are made from the copied data, which can give the original's slugs: give free ones.
- **The standard `Pages` resource doesn't opt in.** A site opts in in its own class, with the relations it needs.

## Consequences

- A Folklore resource opts in as any Panneau resource, with `duplication()`; its repository uses the `DuplicatesEntities` trait and implements the contract. 1.x sites get their duplicate button back this way.
- Deleting the copy deletes nothing of the original's: they share no block, and the media rows of the copy are its own (`medias_pivot` rows of the copy), pointing to the same media.
- **Limits.** A JSON reference synced to a relation that owns its rows (a `HasMany` with the `delete` option) can't be shared: the save of the copy would move the rows to it. The copied children of a `HasMany` are saved with their own data, so a child whose JSON data refers to its parent (a page's `parent`) is moved back to the original by the sync: don't copy the `children` of pages. Anchors or links that point to a block by its id point to the original's block.
