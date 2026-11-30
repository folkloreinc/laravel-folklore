<?php

namespace Folklore\Tests\Feature\Pages;

use Folklore\Models\Block;
use Folklore\Models\Page;
use Folklore\Tests\Feature\Eloquent\JsonDataTestCase;
use Folklore\Tests\Feature\Pages\Fixtures\Article;
use Folklore\Tests\Feature\Pages\Fixtures\Project;
use Folklore\Tests\Feature\Pages\Fixtures\QuoteBlock;
use Folklore\Tests\Feature\Pages\Fixtures\StackBlock;
use Folklore\Tests\Feature\Pages\Fixtures\TextBlock;
use Folklore\Upgrade\Site;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Blocks in models other than pages (docs/decisions/0026): the pages' set (`text`, `stack`),
 * the `articles` set (`quote`, `stack`), articles that declare their blocks with
 * `Json::blocks('articles')`, and projects whose blocks are declared in `site.blocks.models`.
 */
abstract class BlocksPerModelTestCase extends JsonDataTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'site.pages.blocks.types' => ['text' => TextBlock::class, 'stack' => StackBlock::class],
            'site.blocks.sets.articles' => ['types' => ['quote' => QuoteBlock::class, 'stack' => StackBlock::class], 'depth' => 2],
            'site.blocks.models' => [
                Article::class => ['data.blocks' => 'articles'],
                Project::class => ['data.sections.*.blocks' => 'articles'],
            ],
        ]);

        Schema::create('block_articles', function (Blueprint $table) {
            $table->id();
            $table->string('handle')->nullable();
            $table->longText('data')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('block_projects', function (Blueprint $table) {
            $table->id();
            $table->longText('data')->nullable();
            $table->timestamps();
        });
    }

    protected function site(): Site
    {
        return new Site(base_path(), $this->app['config'], $this->app['db']);
    }

    protected function block(string $type, array $data = [], ?string $handle = null): int
    {
        return DB::table('blocks')->insertGetId(['type' => $type, 'handle' => $handle, 'data' => json_encode($data)]);
    }

    /**
     * A 1.1 site: a page with a block; a deleted article with a stack that holds a quote with
     * an image, and a quote in a section; a project with a quote in its second section, and a
     * reference to a block that doesn't exist; a block of a model that declares no blocks.
     *
     * @return array{page: int, article: int, project: int, media: int, blocks: array<string, int>}
     */
    protected function legacySite(): array
    {
        $media = $this->makeMedia();
        $text = $this->block('text', ['body' => 'Page']);
        $nested = $this->block('quote', ['quote' => 'Nested', 'image' => 'medias://'.$media->id]);
        $stack = $this->block('stack', ['blocks' => ['blocks://'.$nested]]);
        $section = $this->block('quote', ['quote' => 'Section'], 'intro');
        $project = $this->block('quote', ['quote' => 'Project']);
        $other = $this->block('quote', ['quote' => 'Other']);

        $pageId = DB::table('pages')->insertGetId(['handle' => 'page', 'data' => json_encode(['blocks' => ['blocks://'.$text]])]);
        $articleId = DB::table('block_articles')->insertGetId([
            'handle' => 'article',
            'deleted_at' => now(),
            'data' => json_encode([
                'title' => 'Article',
                'blocks' => ['block://'.$stack],
                'sections' => [['title' => 'One', 'blocks' => ['blocks://'.$section]]],
            ]),
        ]);
        $projectId = DB::table('block_projects')->insertGetId(['data' => json_encode([
            'sections' => [['title' => 'No blocks'], ['blocks' => ['blocks://'.$project, 'blocks://999']]],
        ])]);

        DB::table('blocks_pivot')->insert([
            ['block_id' => $text, 'blockable_type' => Page::class, 'blockable_id' => $pageId],
            ['block_id' => $stack, 'blockable_type' => Article::class, 'blockable_id' => $articleId],
            ['block_id' => $nested, 'blockable_type' => Block::class, 'blockable_id' => $stack],
            ['block_id' => $section, 'blockable_type' => Article::class, 'blockable_id' => $articleId],
            ['block_id' => $project, 'blockable_type' => Project::class, 'blockable_id' => $projectId],
            ['block_id' => $other, 'blockable_type' => 'App\\Models\\Other', 'blockable_id' => 1],
        ]);

        return [
            'page' => $pageId,
            'article' => $articleId,
            'project' => $projectId,
            'media' => $media->id,
            'blocks' => compact('text', 'nested', 'stack', 'section', 'project', 'other'),
        ];
    }
}
