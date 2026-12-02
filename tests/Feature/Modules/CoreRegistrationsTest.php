<?php

namespace Folklore\Tests\Feature\Modules;

use Folklore\Console\DaemonRestartCommand;
use Folklore\Eloquent\SiteLocaleResolver;
use Folklore\Entities\ModelEntity;
use Folklore\JsonData\Contracts\LocaleResolver;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\Schema\Json;
use Folklore\Pages\BlockRegistry;
use Folklore\Pages\BlocksType;
use Folklore\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the core registers with every module off, as docs/architecture.md lists it
 * ("Configuration and modules"): when this test changes, the docs change with it.
 */
#[Group('core')]
class CoreRegistrationsTest extends TestCase
{
    protected function setUp(): void
    {
        // Macros are static: forget what the tests that ran before registered.
        Json::flushMacros();

        parent::setUp();
    }

    protected function modules(): array
    {
        return [];
    }

    public function test_the_locales_of_json_data_are_the_site_s()
    {
        $this->assertInstanceOf(SiteLocaleResolver::class, $this->app->make(LocaleResolver::class));
    }

    public function test_the_block_registry_is_shared()
    {
        $this->assertTrue($this->app->isShared(BlockRegistry::class));
    }

    public function test_only_the_blocks_macro_is_added_to_the_json_schema()
    {
        $this->assertTrue(Json::hasMacro('blocks'));
        $this->assertFalse(Json::hasMacro('media'));
        $this->assertInstanceOf(BlocksType::class, Json::blocks());
    }

    public function test_entities_are_unwrapped_into_their_models()
    {
        $model = new class extends Model {};
        $entity = new class($model) extends ModelEntity {};

        $this->assertSame($model, JsonData::unwrap($entity));
    }

    public function test_the_media_usages_are_synced_whenever_laravel_mediatheque_is_installed()
    {
        $this->assertCount(trait_exists('Folklore\\Mediatheque\\Concerns\\HasMedias') ? 1 : 0, JsonData::syncers());
    }

    public function test_no_reference_key_is_mapped()
    {
        $this->assertSame([], JsonData::keys());
    }

    public function test_the_console_commands_of_the_core()
    {
        $commands = collect(Artisan::all())
            // The tests load laravel-mediatheque's and laravel-image's providers too
            ->filter(fn (object $command): bool => str_starts_with($command::class, 'Folklore\\')
                && ! str_starts_with($command::class, 'Folklore\\Mediatheque\\')
                && ! str_starts_with($command::class, 'Folklore\\Image\\'))
            ->keys()
            ->sort()
            ->values()
            ->all();

        // The `json-data:*` commands are laravel-json-data's, whose provider the
        // package registers. The `make:*` generators
        // are added in the local environment only.
        $this->assertSame([
            'daemon:restart',
            'folklore:install',
            'folklore:upgrade',
            'json-data:rewrite-references',
            'json-data:sync-references',
        ], $commands);
        $this->assertInstanceOf(DaemonRestartCommand::class, Artisan::all()['daemon:restart']);
    }
}
