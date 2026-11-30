<?php

namespace Folklore\Upgrade;

/**
 * What `folklore:upgrade` converts in the JSON of one model that holds blocks (docs/decisions/0026).
 */
final readonly class ModelBlocksConversion
{
    /**
     * @param  class-string  $model
     * @param  int  $records  The records whose JSON changes, soft-deleted ones included.
     * @param  array<string, array{blocks: int, missing: int}>  $paths  By declared path (`data.sections.*.blocks`): the blocks put into the records, at every level, and the references to rows that don't exist, left out.
     * @param  int  $parents  The `parent://` references of pages rewritten.
     */
    public function __construct(
        public string $model,
        public int $records = 0,
        public array $paths = [],
        public int $parents = 0,
    ) {}

    public function blocks(): int
    {
        return array_sum(array_column($this->paths, 'blocks'));
    }

    public function missing(): int
    {
        return array_sum(array_column($this->paths, 'missing'));
    }
}
