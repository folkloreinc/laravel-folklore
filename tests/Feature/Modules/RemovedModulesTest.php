<?php

namespace Folklore\Tests\Feature\Modules;

use Folklore\ServiceProvider;
use Folklore\Tests\TestCase;
use Folklore\Upgrade\Checks\RemovedModulesCheck;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Group;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The modules and contracts that 2.0 removes (docs/decisions/0012): `folklore:upgrade --check`
 * reports them as removed, so the package doesn't ship them. The package names neither an
 * application's namespace nor another project's.
 */
#[Group('core')]
class RemovedModulesTest extends TestCase
{
    protected function modules(): array
    {
        return [];
    }

    /**
     * As a 1.x site that used the modules: they are on, and PubSubHubbub's config is set.
     *
     * @param  Application  $app
     */
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        foreach (RemovedModulesCheck::MODULES as $module) {
            $app['config']->set('site.modules.'.$module, true);
        }
        $app['config']->set('pubsubhubbub', ['hub' => 'https://pubsubhubbub.example.com']);
    }

    public function test_no_file_of_src_imports_an_application_or_another_project()
    {
        $imports = [];
        foreach ($this->sourceFiles() as $path) {
            foreach (file($path) ?: [] as $number => $line) {
                if (preg_match('/^use\s+\\\\?(App|Urbania)\\\\/', $line) === 1) {
                    $imports[] = $path.':'.($number + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame([], $imports);
    }

    public function test_the_classes_reported_as_removed_dont_ship()
    {
        $src = dirname(__DIR__, 3).'/src/';
        $classes = array_merge(
            RemovedModulesCheck::REMOVED['The site manager'],
            RemovedModulesCheck::REMOVED['Organisations'],
            RemovedModulesCheck::REMOVED['PubSubHubbub'],
            RemovedModulesCheck::REMOVED['The `Contactable` and `LocationType` contracts'],
        );
        foreach ($classes as $class) {
            $path = $src.str_replace('\\', '/', rtrim($class, '\\'));
            if (str_ends_with($class, '\\')) {
                $this->assertDirectoryDoesNotExist($path, $class);
            } else {
                $this->assertFileDoesNotExist($path.'.php', $class);
            }
        }
    }

    public function test_the_modules_are_not_modules_of_the_package()
    {
        $defaults = require dirname(__DIR__, 3).'/config/site.php';
        $this->assertSame(['organisations', 'sites', 'pubsubhubbub'], RemovedModulesCheck::MODULES);
        foreach (RemovedModulesCheck::MODULES as $module) {
            $this->assertArrayNotHasKey($module, ServiceProvider::MODULES);
            $this->assertArrayNotHasKey($module, $defaults['modules']);
        }
    }

    public function test_the_migrations_of_organisations_dont_ship()
    {
        $migrations = array_map('basename', glob(dirname(__DIR__, 3).'/src/migrations/*.php') ?: []);

        $this->assertSame([], preg_grep('/organisation|_roles_table/', $migrations));
        // The `role` column of users stays: the Panneau roles and `users:create` use it
        $this->assertContains('2020_01_01_000000_add_role_to_users.php', $migrations);
    }

    public function test_turning_the_modules_on_registers_nothing()
    {
        $this->assertFalse($this->app->bound('Folklore\\Contracts\\Repositories\\Organisations'));
        $this->assertFalse($this->app->bound('Folklore\\Contracts\\Site\\Factory'));
        $this->assertFalse($this->app->bound('services.pubsubhubbub.manager'));
        $this->assertFalse($this->app->bound('Folklore\\Contracts\\Services\\PubSubHubbub\\Factory'));
        $commands = array_keys(Artisan::all());
        $this->assertNotContains('pubsubhubbub:subscribe', $commands);
        $this->assertNotContains('pubsubhubbub:unsubscribe', $commands);
    }

    /**
     * @return list<string>
     */
    private function sourceFiles(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/src'));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
