<?php

namespace Folklore\Tests\Feature\Modules;

use Folklore\Panneau\EntitiesRepository;
use Folklore\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The classes that `ServiceProvider::MODULES` checks are those the modules use: a check
 * names a package that the module's code needs, at a release that has what it uses.
 */
class ModuleRequirementsTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function requirements(): array
    {
        $requirements = [];
        foreach (ServiceProvider::MODULES as $module => $classes) {
            foreach (array_keys($classes) as $class) {
                $requirements[$module.': '.$class] = [$module, $class];
            }
        }

        return $requirements;
    }

    #[DataProvider('requirements')]
    public function test_each_class_checked_is_used_by_the_package(string $module, string $class): void
    {
        $files = Finder::create()->files()->name('*.php')->in(__DIR__.'/../../../src/Folklore')
            ->notPath(['Upgrade', 'Rector']);
        $pattern = '/(?:^use\s+|\\\\)'.preg_quote($class, '/').'\b/m';
        foreach ($files as $file) {
            if (preg_match($pattern, $file->getContents()) === 1) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        $this->fail("The {$module} module checks {$class}, which no class of the package uses.");
    }

    public function test_the_panneau_module_checks_an_interface_of_the_adapter(): void
    {
        $interfaces = class_implements(EntitiesRepository::class);

        foreach (array_keys(ServiceProvider::MODULES['panneau']) as $class) {
            $this->assertContains($class, $interfaces);
        }
        foreach ($interfaces as $interface) {
            $this->assertTrue(interface_exists($interface), "{$interface} doesn't exist.");
        }
    }

    public function test_the_pages_module_doesnt_need_laravel_locale(): void
    {
        foreach (array_keys(ServiceProvider::MODULES['pages']) as $class) {
            $this->assertStringStartsNotWith('Folklore\\Locale\\', $class);
        }
    }
}
