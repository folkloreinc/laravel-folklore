<?php

namespace Folklore\Tests\Feature\Pages;

use Folklore\Entities\Block;
use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\JsonData\Schema\UnionType;
use Folklore\Pages\BlockLevel;
use Folklore\Pages\BlockPaths;
use Folklore\Pages\BlockRegistry;
use Folklore\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\Group;

/**
 * The block types without the pages module, nor the packages of the modules: a site whose
 * blocks are not on pages (docs/decisions/0026).
 */
#[Group('core')]
class BlocksWithoutPagesTest extends TestCase
{
    protected function modules(): array
    {
        return [];
    }

    public function test_the_types_and_json_blocks_work_without_the_pages_module()
    {
        config(['site.blocks.types' => ['note' => CoreNoteBlock::class, 'other' => CoreNoteBlock::class]]);

        $union = Json::blocks()->onlyTypes('note')->getOf();

        $this->assertInstanceOf(UnionType::class, $union);
        $this->assertSame(['note'], array_keys($union->getVariants()));
        $this->assertInstanceOf(CoreNoteBlock::class, $this->app->make(BlockRegistry::class)->toEntity(['type' => 'note']));
        $this->assertSame(['blocks'], array_keys(BlockPaths::of(new CoreNews)['data']));
    }
}

class CoreNoteBlock extends Block
{
    public static function blockSchema(BlockLevel $level): ObjectType
    {
        return Json::object(['note' => Json::string()])->additional(false);
    }
}

class CoreNews extends Model implements HasJsonDataSchema
{
    protected $casts = ['data' => JsonDataCast::class];

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        return $attribute === 'data' ? Json::object(['blocks' => Json::blocks()->onlyTypes('note')]) : null;
    }
}
