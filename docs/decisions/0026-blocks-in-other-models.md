# 0026: Blocks in the JSON of models other than pages

- Status: proposed
- Date: 2026-11-30
- Issue: [#194](https://github.com/folkloreinc/laravel-folklore/issues/194)
- Amends: [0023](0023-blocks-in-the-page.md) (blocks attached to other models)

## Context

[0023](0023-blocks-in-the-page.md) moved the blocks of pages into the page's JSON, and left the rest aside: "a site that attached blocks to models other than pages keeps those rows". A 1.1 site can attach blocks to any model through the morph `blocks_pivot`, and some keep most of their blocks outside pages: on articles or projects, in a list of sections that each have their own blocks, nested over several levels. Around the conversion, everything was wired to pages: one set of types (`site.pages.blocks.types`), registered with the pages module only; the conversion of `data.blocks` of the pages model only; ids given by the pages repository only; and `--check` gave one total. A site then had to drop `blocks` and `blocks_pivot` with blocks still in them, or keep them forever.

## Decision

- **Named sets of block types.** The pages keep theirs, `site.pages.blocks`. The others are named in `site.blocks.sets`, each with its `types` and `depth`. `BlockRegistry::of($set)` gives the registry of a set; the singleton is the pages'. The registry is bound with or without the pages module: blocks are not a page feature.
- **A list of blocks is a schema node**, `Json::blocks($set = 'pages', $depth = null)` (or `BlockRegistry::of($set)->listSchema($depth)`): a `BlocksType`, a list of the union of the set's types. It is a list for the cast, the rules and the fill, and it marks where a model's blocks are. The page's schema uses it.
- **A block knows its set.** The registry builds a block entity with its set, so a container type reads its own blocks with the types of its set, not with the pages'.
- **The paths of a model's blocks** are the `Json::blocks()` lists of its schema, and the paths that `site.blocks.models` declares (`App\Models\Project::class => ['data.sections.*.blocks' => 'articles']`), with a `*` for each item of a list. The config is for the models that have no schema yet, which is where a 1.1 site starts, and is replayed by the tests and the deployments.
- **Ids in any repository**: `Repositories\Concerns\GivesBlockIds` gives an id to each block without one at the model's paths, at every level, and keeps the others. The pages repository uses it.
- **The conversion covers every model that holds blocks**: the pages model, the models of `site.blocks.models`, and the site's models whose schema declares blocks. It reads their raw rows, soft-deleted ones included, converts `block://` and `blocks://` at each path and every level as it does for pages, and syncs the relations of each record, so the media of its blocks are the record's.
- **A shared block is not copied silently.** A block referenced more than once would be copied into each record, with the same id. `folklore:upgrade` reports it, and refuses to convert the blocks unless it is given `--copy-shared-blocks`.
- **`--check` reads the references, not only the pivot**: `blocks_pivot` by owner type, with what the conversion covers; the references outside the declared paths; the orphans; the broken references and pivot rows; the shared blocks, by the references and by the pivot; the deepest nesting against the depth of the set; the types without a class, and the keys stored for each type; and the other tables whose morph type is a block. It says the tables can be dropped only when no JSON references `blocks` any more and every block of `blocks_pivot` is in its owner's JSON.

## Consequences

- A site declares the paths of the blocks of its other models in `site.blocks.models` (or `Json::blocks()` in their schema), runs `folklore:upgrade --check`, then `folklore:upgrade`, and drops `blocks` and `blocks_pivot` once `--check` says so on every database.
- A model with blocks declares them with `Json::blocks()` instead of `Json::list(app(BlockRegistry::class)->union() ?? Json::any())`, and its repository uses `GivesBlockIds`.
- The pivots that a site declared on its block model, other than the media that the blocks' data references, are reported, not moved: the relation has to exist on the owner first.
- The ids of converted blocks are their former row ids in every model, as for pages.
