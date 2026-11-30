<?php

namespace Folklore\Tests\Feature\Repositories;

use Folklore\Tests\Feature\Pages\BlocksPerModelTestCase;
use Folklore\Tests\Feature\Pages\Fixtures\Article;
use Folklore\Tests\Feature\Pages\Fixtures\ArticleEntity;
use Folklore\Tests\Feature\Pages\Fixtures\Articles;
use Folklore\Tests\Feature\Pages\Fixtures\QuoteBlock;
use Folklore\Tests\Feature\Pages\Fixtures\StackBlock;

/**
 * `GivesBlockIds`: a repository other than the pages one gives an id to each block of its
 * model's paths, at every level, and keeps the ids already given (docs/decisions/0026).
 */
class GivesBlockIdsTest extends BlocksPerModelTestCase
{
    public function test_it_saves_the_blocks_of_another_model_with_ids_at_every_level_and_reads_them_typed()
    {
        $media = $this->makeMedia();
        $articles = new Articles;

        $entity = $articles->create([
            'handle' => 'article',
            'title' => 'Article',
            'blocks' => [
                ['type' => 'quote', 'quote' => 'First', 'image' => 'media://'.$media->uid],
                ['type' => 'stack', 'blocks' => [['type' => 'quote', 'quote' => 'Nested']]],
            ],
            'sections' => [
                ['title' => 'Section', 'blocks' => [['type' => 'quote', 'quote' => 'In a section']]],
            ],
        ]);

        $this->assertInstanceOf(ArticleEntity::class, $entity);
        $data = Article::query()->findOrFail($entity->id())->getRawOriginal('data');
        $data = json_decode(is_string($data) ? $data : '', true);
        $this->assertMatchesRegularExpression('/^blk_[0-9a-z]{26}$/', $data['blocks'][0]['id']);
        $this->assertMatchesRegularExpression('/^blk_/', $data['blocks'][1]['id']);
        $this->assertMatchesRegularExpression('/^blk_/', $data['blocks'][1]['blocks'][0]['id']);
        $this->assertMatchesRegularExpression('/^blk_/', $data['sections'][0]['blocks'][0]['id']);

        $blocks = $entity->blocks();
        $this->assertInstanceOf(QuoteBlock::class, $blocks[0]);
        $this->assertSame('First', $blocks[0]->quote());
        $this->assertInstanceOf(StackBlock::class, $blocks[1]);
        $nested = $blocks[1]->blocks()[0];
        $this->assertInstanceOf(QuoteBlock::class, $nested);
        $this->assertSame('Nested', $nested->quote());
        $this->assertSame('In a section', $entity->sectionBlocks(0)[0]->quote());
    }

    public function test_it_keeps_the_ids_already_given_and_gives_one_to_the_new_blocks()
    {
        $articles = new Articles;
        $entity = $articles->create([
            'blocks' => [['id' => '12', 'type' => 'stack', 'blocks' => [['id' => 'blk_kept', 'type' => 'quote', 'quote' => 'Kept']]]],
        ]);

        $articles->update($entity->id(), [
            'blocks' => [
                ['id' => '12', 'type' => 'stack', 'blocks' => [
                    ['id' => 'blk_kept', 'type' => 'quote', 'quote' => 'Kept'],
                    ['type' => 'quote', 'quote' => 'New'],
                ]],
            ],
        ]);

        $blocks = $articles->findById($entity->id())?->blocks();
        $this->assertNotNull($blocks);
        $this->assertSame('12', $blocks[0]->id());
        $this->assertSame('blk_kept', $blocks[0]->blocks()[0]->id());
        $this->assertMatchesRegularExpression('/^blk_[0-9a-z]{26}$/', $blocks[0]->blocks()[1]->id());
    }
}
