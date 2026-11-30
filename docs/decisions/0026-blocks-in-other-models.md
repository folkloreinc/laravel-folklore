# 0026: Blocks in the JSON of models other than pages

- Status: proposed
- Date: 2026-11-30
- Issue: [#194](https://github.com/folkloreinc/laravel-folklore/issues/194)
- Amends: [0023](0023-blocks-in-the-page.md) (the key of the block types, and blocks attached to other models)

## Context

[0023](0023-blocks-in-the-page.md) moved the blocks of pages into the page's JSON, and left the rest aside: "a site that attached blocks to models other than pages keeps those rows". A 1.1 site can attach blocks to any model through the morph `blocks_pivot`, and some keep most of their blocks outside pages: on articles or projects, in a list of sections that each have their own blocks, nested over several levels. Around the conversion, everything was wired to pages: the types in `site.pages.blocks.types`, registered with the pages module only; the conversion of `data.blocks` of the pages model only; ids given by the pages repository only; and `--check` gave one total. A site then had to drop `blocks` and `blocks_pivot` with blocks still in them, or keep them forever.

A site has one set of block types, shared by its models: the types are the site's, as the `BlockTypes` of the Panneau plugin are, and what differs from one model to another is which of them a list offers. The `Blocks` field of Panneau already says it per field, with `onlyTypes()` and `exceptTypes()`.

## Decision

- **One registry of block types for the site, `site.blocks`** (`types` and `depth`), bound with or without the pages module: blocks are not a page feature. `site.pages.blocks`, where the alphas declared them, is still read while `site.blocks.types` is empty, and is deprecated; when both have types, `site.blocks` wins and `site.pages.blocks` is ignored. `folklore:upgrade --check` reports either case, and `folklore:install` writes the standard types to `site.blocks`, or to `site.pages.blocks` while the site declares its types there, so that they aren't split between both keys.
- **A list of blocks is a schema node**, `Json::blocks($depth = null)` (or `BlockRegistry::listSchema()`): a `BlocksType`, a list of the union of the types. It is a list for the cast, the rules and the fill, and it marks where a model's blocks are. The page's schema uses it.
- **A model restricts its types in its schema**, with the vocabulary of the Panneau field: `Json::blocks()->onlyTypes('quote', 'stack')`, `->exceptTypes('stack')`, `->depth(2)`. The restriction is the list's only: the blocks of a block are the next level's types, all of them unless the container type restricts them in its `blockSchema()` (`$level->blocks()->exceptTypes('stack')`), as the nested `Blocks` field of its Panneau type does. A list of sections offers other types within its sections, which inheriting the restriction would forbid.
- **The paths of a model's blocks** are the `Json::blocks()` lists of its `jsonDataSchema()`, at any path (`sections.*.blocks`), and nothing else. A 1.1 model has no schema: it gets an open one before the conversion (`Json::object([...])->additional()`), with only its lists of blocks. A schema that can't be read throws (`InvalidBlockSchema`) instead of leaving the model's blocks out: `folklore:upgrade` stops before it writes, and `--check` reports it as breaking.
- **Ids in any repository**: `Repositories\Concerns\GivesBlockIds` gives an id to each block without one in the model's lists, at every level, and keeps the others. Below the first level, it follows the schema of each block's type, so a container that keeps its blocks under another key (`columns.*.items`) gets its ids; a block of no known type, under its `blocks` key. The pages repository uses it.
- **The conversion covers every model that holds blocks**: the pages model, and the site's models whose schema declares blocks (the models in its code, and those given with `--model`). It reads their raw rows, soft-deleted ones included, converts `block://` and `blocks://` at each path and every level as it does for pages, and syncs the relations of each record, so the media of its blocks are the record's.
- **A shared block is not copied silently.** A block referenced more than once would be copied into each record, with the same id. `folklore:upgrade` reports it, and refuses to convert the blocks unless it is given `--copy-shared-blocks`.
- **`--check` reads the references, not only the pivot**: `blocks_pivot` by owner type, with what the conversion covers; the references outside the declared lists; the orphans; the broken references and pivot rows; the shared blocks, by the references and by the pivot; the deepest nesting against the depth of each list; the types that a list doesn't offer, and the keys stored for each type; and the other tables whose morph type is a block. It says the tables can be dropped only when no JSON references `blocks` any more and every block of `blocks_pivot` is in its owner's JSON.
- **The Panneau plugin reads the same registry**: the `BlockTypes` offer the types of `site.blocks.types` that declare their fields, and a `Blocks` field without `maxDepth()` has the depth of `site.blocks.depth`, as `Json::blocks()` has. A resource restricts its field as the model restricts its list.

Considered: named sets of types (`site.blocks.sets.{name}`) beside the pages' set, and the paths of a model's blocks in `site.blocks.models`. Two keys did the same thing, a magic `pages` set was the default everywhere, the Panneau plugin offered one set while a model validated another, and no site has needed more than one set; the paths in the config were a second source beside the schema, which a 1.1 model gets anyway.

## Consequences

- A site moves `site.pages.blocks` to `site.blocks`.
- A site writes a schema for each model that holds blocks, declares its lists with `Json::blocks()`, runs `folklore:upgrade --check`, then `folklore:upgrade`, and drops `blocks` and `blocks_pivot` once `--check` says so on every database.
- A model with blocks declares them with `Json::blocks()` instead of `Json::list(app(BlockRegistry::class)->union() ?? Json::any())`, its repository uses `GivesBlockIds`, and its entities read them with `app(BlockRegistry::class)->toEntities(...)`.
- The restriction of a list is written twice, in the model's schema and in the resource's `Blocks` field, in the same words.
- The pivots that a site declared on its block model, other than the media that the blocks' data references, are reported, not moved: the relation has to exist on the owner first.
- The ids of converted blocks are their former row ids in every model, as for pages.
