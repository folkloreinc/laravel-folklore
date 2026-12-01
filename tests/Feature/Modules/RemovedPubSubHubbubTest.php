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
 * PubSubHubbub is removed in 2.0 (docs/decisions/0012): `folklore:upgrade --check` reports
 * it as removed, so the package doesn't ship it. The package names neither an application's
 * namespace nor another project's.
 */
#[Group('core')]
class RemovedPubSubHubbubTest extends TestCase
{
    protected function modules(): array
    {
        return [];
    }

    /**
     * As a 1.x site that used the module: it is on, and its config is set.
     *
     * @param  Application  $app
     */
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('site.modules.pubsubhubbub', true);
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
        foreach (RemovedModulesCheck::REMOVED['PubSubHubbub'] as $class) {
            $path = $src.str_replace('\\', '/', rtrim($class, '\\'));
            if (str_ends_with($class, '\\')) {
                $this->assertDirectoryDoesNotExist($path, $class);
            } else {
                $this->assertFileDoesNotExist($path.'.php', $class);
            }
        }
    }

    public function test_the_module_is_not_a_module_of_the_package()
    {
        $this->assertContains('pubsubhubbub', RemovedModulesCheck::MODULES);
        $this->assertArrayNotHasKey('pubsubhubbub', ServiceProvider::MODULES);
        $defaults = require dirname(__DIR__, 3).'/config/site.php';
        $this->assertArrayNotHasKey('pubsubhubbub', $defaults['modules']);
    }

    public function test_turning_the_module_on_registers_nothing()
    {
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
