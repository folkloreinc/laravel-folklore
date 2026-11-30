<?php

namespace Folklore\Upgrade;

/**
 * What `folklore:upgrade` converts in the JSON of the models that hold blocks (docs/decisions/0023,
 * 0026): the `block://` and `blocks://` references of their blocks into the blocks' objects, and
 * the `parent://` references of the pages into `page://`.
 */
final readonly class BlocksConversion
{
    /**
     * @param  class-string  $model  The pages model, or the first model that holds blocks.
     * @param  int  $pages  The pages whose data changes.
     * @param  int  $blocks  The blocks put into their record, at every level, in every model.
     * @param  int  $parents  The `parent://` references rewritten.
     * @param  int  $missing  The references to rows of `blocks` that don't exist, left out.
     * @param  int  $left  The rows of `blocks_pivot` that the conversion doesn't cover: of blocks that no record references, or of models that don't hold blocks.
     * @param  list<ModelBlocksConversion>  $models  What changes in each model.
     * @param  array<string, int>  $leftByOwner  The rows of `blocks_pivot` left, by owner type.
     * @param  array<int, int>  $shared  The blocks referenced more than once, which the conversion would copy: how many times, by id.
     */
    public function __construct(
        public string $model,
        public int $pages = 0,
        public int $blocks = 0,
        public int $parents = 0,
        public int $missing = 0,
        public int $left = 0,
        public array $models = [],
        public array $leftByOwner = [],
        public array $shared = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->records() === 0;
    }

    /**
     * The records whose JSON changes, in every model.
     */
    public function records(): int
    {
        return array_sum(array_map(fn (ModelBlocksConversion $model) => $model->records, $this->models));
    }

    /**
     * What changes in a model.
     */
    public function of(string $model): ?ModelBlocksConversion
    {
        foreach ($this->models as $conversion) {
            if ($conversion->model === $model) {
                return $conversion;
            }
        }

        return null;
    }
}
