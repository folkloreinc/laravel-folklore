<?php

namespace Folklore\Pages;

use Folklore\JsonData\Schema\UnionType;

/**
 * A level of blocks, given to the schema of each type (`DeclaresBlockSchema`): a type that
 * holds blocks gets them from `blocks()`, the blocks of the next level, and may restrict their
 * types (`->exceptTypes('stack')`), as the nested `Blocks` field of its Panneau type does
 * (docs/decisions/0026). Below the depth, a type that asks for them isn't offered, as
 * Panneau's `Blocks` field doesn't offer it (docs/decisions/0022).
 */
final class BlockLevel
{
    private bool $exceeded = false;

    /**
     * @param  int  $level  The level, from 1 for the blocks of a model's list.
     * @param  int  $depth  The deepest level.
     *
     * @internal
     */
    public function __construct(
        private readonly BlockRegistry $registry,
        public readonly int $level,
        public readonly int $depth,
    ) {}

    /**
     * The blocks of a block: a list of the next level's types, all of the site's unless the
     * type restricts them (`->exceptTypes('stack')`). The restriction of the list the block
     * is in doesn't apply: a list of sections offers other types within them.
     */
    public function blocks(): BlocksType
    {
        $list = new BlocksType($this->registry, $this->level + 1, $this->depth);
        // Below the depth, or when no type is offered at the next level, the list is of any value
        if (! $list->getOf() instanceof UnionType) {
            $this->exceeded = true;
        }

        return $list;
    }

    /**
     * Whether the type asked for blocks deeper than the depth, where it isn't offered.
     *
     * @internal
     */
    public function exceeded(): bool
    {
        return $this->exceeded;
    }
}
