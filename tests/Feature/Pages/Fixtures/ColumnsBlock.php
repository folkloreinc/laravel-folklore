<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\Entities\Block;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\Pages\BlockLevel;

/**
 * A container type whose blocks are in its columns, under another key than `blocks`, and
 * which offers no columns within columns.
 */
class ColumnsBlock extends Block
{
    public static function blockSchema(BlockLevel $level): ObjectType
    {
        return Json::object([
            'columns' => Json::list(Json::object([
                'width' => Json::integer(),
                'items' => $level->blocks()->exceptTypes('columns'),
            ])),
        ])->additional(false);
    }
}
