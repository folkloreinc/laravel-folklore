<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\Entities\Block;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\Pages\BlockLevel;

/**
 * A quote of the articles' set of blocks, with an image.
 */
class QuoteBlock extends Block
{
    public static function blockSchema(BlockLevel $level): ObjectType
    {
        return Json::object([
            'quote' => Json::string(),
            'image' => Json::media(),
        ])->additional(false);
    }

    public function quote(): ?string
    {
        $quote = $this->data['quote'] ?? null;

        return is_string($quote) ? $quote : null;
    }
}
