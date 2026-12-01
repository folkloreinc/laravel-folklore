<?php

namespace Folklore\Tests\Unit\Site;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

#[Group('core')]
class ConfigKeysTest extends TestCase
{
    /**
     * The `site.*` keys read in `src` that `config/site.php` leaves out, and why.
     *
     * @var array<string, string>
     */
    private const array LEFT_OUT = [
        // The site manager of the `sites` module, removed in 2.0.
        'site.sites' => 'sites module',
        'site.default' => 'sites module',
        // Deprecated: read while `site.blocks.types` is empty.
        'site.pages.blocks' => 'deprecated',
        // Documented in a comment: a value would replace the repository's `$downloadMaxSize`.
        'site.medias.download.max_size' => 'comment',
    ];

    public function test_every_site_key_read_in_src_is_in_the_config(): void
    {
        $path = dirname(__DIR__, 3).'/config/site.php';
        $config = ['site' => require $path];
        $source = (string) file_get_contents($path);

        $keys = $this->keysReadInSource();
        $this->assertNotEmpty($keys);

        foreach ($keys as $key => $file) {
            if (($reason = self::LEFT_OUT[$key] ?? null) === 'comment') {
                $this->assertStringContainsString("// '".Arr::last(explode('.', $key))."' =>", $source, "{$key}, read in {$file}, is documented in a comment of config/site.php.");

                continue;
            }
            if (! is_null($reason)) {
                $this->assertFalse(Arr::has($config, $key), "{$key} is left out of config/site.php ({$reason}): remove it from LEFT_OUT.");

                continue;
            }

            $this->assertTrue(Arr::has($config, $key), "{$key}, read in {$file}, is missing from config/site.php.");
        }
    }

    /**
     * The complete `site.*` keys written as string literals in `src`, with a file that reads
     * each one. Prefixes that code completes (`'site.modules.'.$name`) are left out.
     *
     * @return array<string, string>
     */
    private function keysReadInSource(): array
    {
        $keys = [];
        $files = Finder::create()->files()->name('*.php')->in(dirname(__DIR__, 3).'/src');
        foreach ($files as $file) {
            preg_match_all('/[\'"](site(?:\.[A-Za-z0-9_]+)+)[\'"]/', $file->getContents(), $matches);
            foreach ($matches[1] as $key) {
                if ($key !== 'site.php') {
                    $keys[$key] ??= $file->getRelativePathname();
                }
            }
        }
        ksort($keys);

        return $keys;
    }
}
