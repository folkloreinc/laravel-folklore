<?php

namespace Folklore\Tests\Feature\Pages;

use Folklore\Eloquent\JsonData;
use Folklore\JsonData\Console\JsonReferencesRewriteCommand;
use Folklore\Models\Block;
use Folklore\Models\Page;
use Folklore\Pages\PagesModelsDiscovery;
use Folklore\Tests\Feature\Eloquent\JsonDataTestCase;
use Folklore\Tests\Feature\Pages\Fixtures\SiteModels\SitePage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The models of the pages module that `json-data:sync-references` and
 * `json-data:rewrite-references` discover: not the module's when the site's extend them (#133).
 */
class PagesModelsDiscoveryTest extends JsonDataTestCase
{
    /**
     * A page and its child, whose `data.parent` is a string of the site's, not a reference.
     */
    private function pagesWithParent(): int
    {
        $parent = DB::table('pages')->insertGetId(['handle' => 'about', 'data' => json_encode(['title' => 'About'])]);
        DB::table('pages')->insert(['handle' => 'team', 'parent_id' => $parent, 'data' => json_encode(['title' => 'Team', 'parent' => 'about'])]);

        return $parent;
    }

    private function runCommand(string $command, array $parameters = []): string
    {
        Artisan::call($command, $parameters);

        return Artisan::output();
    }

    public function test_sync_references_reads_the_pages_as_the_site_page_model_only()
    {
        config(['site.pages.model' => SitePage::class]);
        $parent = $this->pagesWithParent();

        $output = $this->runCommand('json-data:sync-references', ['--dry-run' => true, '--verbose' => true]);

        $this->assertStringNotContainsString(Page::class, $output);
        $this->assertStringNotContainsString('parent: detach', $output);
        $this->assertStringContainsString(SitePage::class, $output);

        $this->runCommand('json-data:sync-references');
        $this->assertSame($parent, (int) DB::table('pages')->where('handle', 'team')->value('parent_id'));
    }

    public function test_a_site_without_its_own_page_model_reads_the_module_model()
    {
        $this->pagesWithParent();

        $output = $this->runCommand('json-data:sync-references', ['--dry-run' => true, '--verbose' => true]);

        $this->assertStringContainsString(Page::class, $output);
        $this->assertStringContainsString(Block::class, $output);
    }

    public function test_rewrite_references_reads_the_pages_as_the_site_page_model_only()
    {
        config(['site.pages.model' => SitePage::class]);
        JsonData::map(['sitepage' => SitePage::class, 'sitepagehandle' => [SitePage::class, 'handle']]);
        $this->pagesWithParent();

        $output = $this->runCommand('json-data:rewrite-references', ['--from' => 'sitepage', '--to' => 'sitepagehandle', '--dry-run' => true]);

        $this->assertStringNotContainsString(Page::class, $output);
        $this->assertStringContainsString(SitePage::class, $output);
    }

    public function test_rewrite_references_of_a_site_without_its_own_page_model_reads_the_module_model()
    {
        JsonData::map(['pageid' => Page::class, 'pagehandle' => [Page::class, 'handle']]);
        $this->pagesWithParent();

        $output = $this->runCommand('json-data:rewrite-references', ['--from' => 'pageid', '--to' => 'pagehandle', '--dry-run' => true]);

        $this->assertStringContainsString(Page::class, $output);
    }

    public function test_a_model_of_the_site_directory_that_extends_a_module_model_replaces_it()
    {
        $discovery = new PagesModelsDiscovery(__DIR__.'/Fixtures/SiteModels', 'Folklore\\Tests\\Feature\\Pages\\Fixtures\\SiteModels\\');

        // The commands discover the site's model from its directory: it isn't added again
        $this->assertSame([Block::class], $discovery());
        $this->assertSame([Page::class, Block::class], (new PagesModelsDiscovery(__DIR__.'/Fixtures/missing'))());
    }

    public function test_a_page_model_outside_the_site_directory_is_added()
    {
        config(['site.pages.model' => SitePage::class]);

        $this->assertSame([SitePage::class, Block::class], (new PagesModelsDiscovery(__DIR__.'/Fixtures/missing'))());
    }

    public function test_the_block_model_is_left_out_once_its_table_is_dropped()
    {
        Schema::drop('blocks');

        $this->assertSame([Page::class], (new PagesModelsDiscovery(__DIR__.'/Fixtures/missing'))());
        $this->assertSame(0, Artisan::call('json-data:sync-references', ['--dry-run' => true]));
        $this->assertStringNotContainsString(Block::class, Artisan::output());
    }

    public function test_the_service_provider_discovers_the_pages_models()
    {
        $classes = [];
        foreach (JsonReferencesRewriteCommand::discoverers() as $discoverer) {
            array_push($classes, ...$discoverer());
        }

        $this->assertSame([Page::class, Block::class], $classes);
    }
}
