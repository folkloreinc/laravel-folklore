<?php

namespace Folklore\Pages;

use Folklore\JsonData\Schema\ListType;
use Folklore\JsonData\Schema\Type;

/**
 * A list of blocks in a JSON schema (docs/decisions/0026): the union of the types of a set
 * of blocks, built down to a depth. It is a list for the cast, the rules and the fill, and
 * tells the repositories (`GivesBlockIds`) and `folklore:upgrade` where the blocks of a
 * model are. Made by `Json::blocks()` or `BlockRegistry::listSchema()`.
 */
class BlocksType extends ListType
{
    /**
     * @param  string  $set  The set of types (`BlockRegistry::PAGES` for the pages').
     * @param  int  $depth  The deepest level of blocks, from 1 for this list.
     * @param  Type  $of  The union of the set's types, or any value when the set has none.
     */
    public function __construct(
        public readonly string $set,
        public readonly int $depth,
        Type $of,
    ) {
        parent::__construct($of);
    }
}
