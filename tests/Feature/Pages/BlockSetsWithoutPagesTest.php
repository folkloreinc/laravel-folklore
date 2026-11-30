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
 * The sets of block types without the pages module, nor the packages of the modules: a site
 * whose blocks are not on pages (docs/decisions/0026).
 */
#[Group('core')]
class BlockSetsWithoutPagesTest extends TestCase
{
    protected function modules(): array
    {
        return [];
    }

    public function test_a_set_and_json_blocks_work_without_the_pages_module()
    {
        config(['site.blocks.sets.news' => ['types' => ['note' => CoreNoteBlock::class]]]);

        $union = Json::blocks('news')->getOf();

        $this->assertInstanceOf(UnionType::class, $union);
        $this->assertSame(['note'], array_keys($union->getVariants()));
        $this->assertInstanceOf(CoreNoteBlock::class, BlockRegistry::of('news')->toEntity(['type' => 'note']));
        $this->assertSame(['data' => ['blocks' => 'news']], BlockPaths::of(new CoreNews));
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
        return $attribute === 'data' ? Json::object(['blocks' => Json::blocks('news')]) : null;
    }
}
