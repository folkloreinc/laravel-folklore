<?php

namespace Folklore\Tests;

use Folklore\Eloquent\JsonData;
use Folklore\Eloquent\MediaReferences;
use Folklore\Image\ImageServiceProvider;
use Folklore\JsonData\Console\JsonReferencesRewriteCommand;
use Folklore\Mediatheque\Console\InstallCommand;
use Folklore\Mediatheque\Contracts\Models\Media;
use Folklore\ServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as BaseTestCase;

class TestCase extends BaseTestCase
{
    /**
     * Define environment setup.
     *
     * @param  Application  $app
     * @return void
     */
    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'testbench');
        $app['config']->set('database.connections.testbench', $this->getTestDatabaseConnection());

        $app->usePublicPath(__DIR__.'/fixture');
    }

    /**
     * Sets the modules before the service provider registers, as a site's
     * config/site.php does: Testbench only calls getEnvironmentSetUp() after.
     *
     * @param  Application  $app
     */
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        foreach (array_keys(ServiceProvider::MODULES) as $module) {
            $app['config']->set('site.modules.'.$module, in_array($module, $this->modules(), true));
        }

        // As a site upgraded from 1.x, which writes `medias://12`
        $app['config']->set('site.medias.reference_key', 'medias');
    }

    /**
     * The registry of keys and the models discovered by the commands of laravel-json-data
     * are static: a new application maps its keys and adds its models again.
     */
    protected function refreshApplication()
    {
        JsonData::flush();
        JsonReferencesRewriteCommand::flushDiscoverers();

        parent::refreshApplication();
    }

    protected function tearDown(): void
    {
        // The registry of keys and the media handler's callbacks are static
        JsonData::flush();
        if (class_exists(MediaReferences::class) && interface_exists(Media::class)) {
            MediaReferences::ingestUsing(null);
            MediaReferences::allowUsing(null);
        }

        parent::tearDown();
    }

    /**
     * The modules turned on. The 1.x tests cover every module but PubNub, whose
     * SDK isn't installed: its broadcaster is tested without the service provider.
     *
     * @return list<string>
     */
    protected function modules(): array
    {
        return array_values(array_diff(array_keys(ServiceProvider::MODULES), ['pubnub']));
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Unlike SQLite in memory, a database server keeps its tables from one
        // test to the next.
        if ($this->app['config']->get('database.connections.testbench.driver') !== 'sqlite') {
            $this->artisan('db:wipe', ['--database' => 'testbench']);
        }
    }

    /**
     * Runs laravel-mediatheque 2's migrations, which a site publishes with
     * `mediatheque:install`: the media, their files and `medias_pivot`.
     */
    protected function migrateMediatheque(): void
    {
        foreach (InstallCommand::migrations() as $migration) {
            $this->artisan('migrate', ['--database' => 'testbench', '--path' => $migration, '--realpath' => true]);
        }
    }

    /**
     * SQLite in memory by default. Set DB_DRIVER to `mysql` or `pgsql`, with
     * DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD, to run the
     * tests against a MySQL or PostgreSQL server, as CI does.
     */
    protected function getTestDatabaseConnection(): array
    {
        $driver = env('DB_DRIVER', 'sqlite');
        if ($driver === 'sqlite') {
            return [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ];
        }

        if ($driver === 'pgsql') {
            return [
                'driver' => 'pgsql',
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', '5432'),
                'database' => env('DB_DATABASE', 'testing'),
                'username' => env('DB_USERNAME', 'postgres'),
                'password' => env('DB_PASSWORD', ''),
                'charset' => 'utf8',
                'prefix' => '',
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ];
        }

        return [
            'driver' => $driver,
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'testing'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ];
    }

    protected function getPackageProviders($app)
    {
        // laravel-mediatheque and laravel-image are only installed for the modules' tests
        return array_values(array_filter([
            ServiceProvider::class,
            \Folklore\Mediatheque\ServiceProvider::class,
            ImageServiceProvider::class,
        ], fn (string $provider) => class_exists($provider)));
    }

    protected function getPackageAliases($app)
    {
        return [];
    }
}
