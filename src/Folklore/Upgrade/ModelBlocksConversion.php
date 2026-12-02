<?php

namespace Folklore\Upgrade;

/**
 * What `folklore:upgrade` converts in the JSON of one model that holds blocks (docs/decisions/0026).
 *
 * @internal
 */
final readonly class ModelBlocksConversion
{
    /**
     * @param  class-string  $model
     * @param  int  $records  The records whose JSON changes, soft-deleted ones included.
     * @param  array<string, array{blocks: int, missing: int, circular: int}>  $paths  By declared path (`data.sections.*.blocks`): the blocks put into the records, at every level, the references to rows that don't exist, and those to one of their own parents, left out.
     * @param  int  $parents  The `parent://` references of pages rewritten.
     * @param  int  $relations  The records whose relations the sync changes (the media of their blocks), whether their JSON changes or not.
     * @param  int  $skipped  The records left as they are, since a block they reference has data that can't be read.
     */
    public function __construct(
        public string $model,
        public int $records = 0,
        public array $paths = [],
        public int $parents = 0,
        public int $relations = 0,
        public int $skipped = 0,
    ) {}

    public function blocks(): int
    {
        return array_sum(array_column($this->paths, 'blocks'));
    }

    public function missing(): int
    {
        return array_sum(array_column($this->paths, 'missing'));
    }

    public function circular(): int
    {
        return array_sum(array_column($this->paths, 'circular'));
    }
}
