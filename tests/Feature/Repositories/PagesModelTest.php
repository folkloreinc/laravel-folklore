<?php

namespace Folklore\Tests\Feature\Repositories;

use Cviebrock\EloquentSluggable\ServiceProvider as SluggableServiceProvider;
use Folklore\Contracts\Entities\HasModel;
use Folklore\Contracts\Repositories\Pages;
use Folklore\JsonData\Exceptions\InvalidJsonData;
use Folklore\Tests\Feature\Pages\Fixtures\ClosedPage;
use Folklore\Tests\Feature\Pages\Fixtures\TextBlock;
use Folklore\Tests\TestCase;
use Illuminate\Support\Facades\DB;

/**
 * The pages repository reads and writes the model of `site.pages.model`, and fills its data
 * through the model's schema.
 */
class PagesModelTest extends TestCase
{
    protected Pages $pages;

    protected function getPackageProviders($app)
    {
        return array_merge(parent::getPackageProviders($app), [SluggableServiceProvider::class]);
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('locale.locales', ['fr', 'en']);
        $app['config']->set('app.fallback_locale', 'fr');
        $app['config']->set('site.blocks.types', ['text' => TextBlock::class]);
        $app['config']->set('site.pages.model', ClosedPage::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrateMediatheque();
        $this->artisan('migrate', [
            '--database' => 'testbench',
            '--path' => __DIR__.'/../../../src/migrations/2021_01_01_000000_create_pages_table.php',
            '--realpath' => true,
        ]);

        $this->pages = $this->app->make(Pages::class);
    }

    public function test_it_returns_and_saves_the_model_of_the_config()
    {
        $page = $this->pages->create([
            'handle' => 'about',
            'title' => ['fr' => 'À propos', 'en' => 'About'],
            'subtitle' => ['fr' => 'Qui sommes-nous', 'en' => 'Who we are'],
            'blocks' => [['type' => 'text', 'body' => 'First']],
        ]);

        $this->assertInstanceOf(HasModel::class, $page);
        $this->assertInstanceOf(ClosedPage::class, $page->getModel());
        $this->assertInstanceOf(ClosedPage::class, $this->pageModel($this->pages->findById($page->id())));
        $this->assertInstanceOf(ClosedPage::class, $this->pageModel($this->pages->findByHandle('about')));
        $this->assertInstanceOf(ClosedPage::class, $this->pageModel($this->pages->get()->first()));

        $this->pages->update($page->id(), ['subtitle' => ['en' => 'About us']]);

        $data = json_decode((string) DB::table('pages')->where('id', $page->id())->value('data'), true);
        $this->assertSame(['fr' => 'Qui sommes-nous', 'en' => 'About us'], $data['subtitle']);
        $this->assertSame(['fr' => 'À propos', 'en' => 'About'], $data['title']);
        $this->assertSame('First', $data['blocks'][0]['body']);
    }

    public function test_an_unknown_key_is_refused_when_the_root_is_closed()
    {
        $this->expectException(InvalidJsonData::class);

        $this->pages->create([
            'title' => ['fr' => 'À propos'],
            'unknown' => 'value',
        ]);
    }

    public function test_an_unknown_key_is_not_saved()
    {
        $page = $this->pages->create(['title' => ['fr' => 'À propos']]);

        try {
            $this->pages->update($page->id(), ['unknown' => 'value']);
            $this->fail('The unknown key was accepted.');
        } catch (InvalidJsonData) {
        }

        $data = json_decode((string) DB::table('pages')->where('id', $page->id())->value('data'), true);
        $this->assertArrayNotHasKey('unknown', $data);
    }

    private function pageModel(mixed $entity): mixed
    {
        return $entity instanceof HasModel ? $entity->getModel() : null;
    }
}
