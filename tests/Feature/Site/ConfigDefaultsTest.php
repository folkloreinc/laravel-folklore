<?php

namespace Folklore\Tests\Feature\Site;

use Folklore\Eloquent\JsonData;
use Folklore\Eloquent\MediaReferences;
use Folklore\Models\Media;
use Folklore\Repositories\Medias;
use Folklore\Tests\TestCase;
use Illuminate\Foundation\Application;

/**
 * The defaults of `config/site.php`, merged under the site's config, keep the behaviour of
 * the code that reads them.
 */
class ConfigDefaultsTest extends TestCase
{
    /**
     * Without the `medias` key of the base test case, which sets an upgraded site's
     * `reference_key`, as a site whose config/site.php has no `medias` key: the package's
     * `medias` is merged as it is.
     *
     * @param  Application  $app
     */
    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $site = $app['config']->get('site');
        unset($site['medias']);
        $app['config']->set('site', $site);
    }

    public function test_the_media_references_keys_are_merged_with_their_defaults(): void
    {
        $this->assertNull(config('site.medias.references.accept'));
        $this->assertTrue(config('site.medias.references.other_key'));
    }

    public function test_every_form_but_urls_is_accepted_by_default_and_the_strict_ones_under_enforce_map(): void
    {
        $this->assertSame(['model', 'reference', 'uid', 'legacy_id', 'file'], (new MediaReferences)->acceptedForms());

        JsonData::enforceMap();

        $this->assertSame(MediaReferences::STRICT, (new MediaReferences)->acceptedForms());
    }

    public function test_both_media_keys_are_mapped_by_default(): void
    {
        $this->assertSame(['media', 'medias'], JsonData::keysFor(Media::class));
    }

    public function test_downloads_are_allowed_from_no_host_by_default(): void
    {
        $this->assertTrue(array_key_exists('allowed_hosts', config('site.medias.download')));
        $this->assertNull(config('site.medias.download.allowed_hosts'));
    }

    public function test_the_max_size_of_downloads_is_left_to_the_repository(): void
    {
        $this->assertFalse(array_key_exists('max_size', config('site.medias.download')));

        $medias = new class extends Medias
        {
            protected int $downloadMaxSize = 2048;

            public function __construct() {}

            public function maxSize(): ?int
            {
                return $this->getDownloadMaxSize();
            }
        };

        $this->assertSame(2048, $medias->maxSize());
    }
}
