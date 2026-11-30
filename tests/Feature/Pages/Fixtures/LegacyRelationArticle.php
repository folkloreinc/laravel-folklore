<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\Contracts\Eloquent\HasJsonDataRelations;
use Folklore\Models\Block;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * An article that kept the 1.x declaration of its blocks as a relation, through
 * `blocks_pivot`, beside its schema.
 */
class LegacyRelationArticle extends Article implements HasJsonDataRelations
{
    public function getJsonDataRelations($key, $value, $attributes = [])
    {
        return $key === 'data' ? ['blocks.*' => 'blocks'] : [];
    }

    /**
     * @return MorphToMany<Block, $this>
     */
    public function blocks(): MorphToMany
    {
        return $this->morphToMany(Block::class, 'blockable', 'blocks_pivot');
    }
}
