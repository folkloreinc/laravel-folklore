<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * A model as a 1.1 site has it, with no schema: the paths of its blocks are declared in
 * `site.blocks.models`.
 */
class Project extends Model
{
    protected $table = 'block_projects';

    protected $casts = [
        'data' => 'array',
    ];
}
