<?php

namespace Folklore\Tests\Feature\Upgrade;

use Folklore\Contracts\Entities\Contact;
use Folklore\Contracts\Services\CustomerIo\Customer;
use Folklore\Eloquent\JsonData;
use Folklore\Models\Media;
use Folklore\ServiceProvider;
use Folklore\Tests\Feature\Pages\Fixtures\QuoteBlock;
use Folklore\Tests\Feature\Pages\Fixtures\StackBlock;
use Folklore\Tests\Feature\Pages\Fixtures\TextBlock;
use Folklore\Tests\Feature\Upgrade\Fixtures\BlocksArticle;
use Folklore\Tests\Feature\Upgrade\Fixtures\BrokenModel;
use Folklore\Tests\Feature\Upgrade\Fixtures\CastArticle;
use Folklore\Tests\Feature\Upgrade\Fixtures\DocumentArticle;
use Folklore\Tests\Feature\Upgrade\Fixtures\LegacyArticle;
use Folklore\Tests\Feature\Upgrade\Fixtures\UndeclaredArticle;
use Folklore\Tests\Feature\Upgrade\Fixtures\UnreadableModel;
use Folklore\Tests\TestCase;
use Folklore\Upgrade\Checks\BlocksCheck;
use Folklore\Upgrade\Checks\Check;
use Folklore\Upgrade\Checks\DeprecatedApiCheck;
use Folklore\Upgrade\Checks\JsonCodeCheck;
use Folklore\Upgrade\Checks\MediasCheck;
use Folklore\Upgrade\Checks\ModulesCheck;
use Folklore\Upgrade\Checks\PackagesCheck;
use Folklore\Upgrade\Checks\PanneauContractsCheck;
use Folklore\Upgrade\Checks\RemovedModulesCheck;
use Folklore\Upgrade\Checks\StoredReferencesCheck;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\Severity;
use Folklore\Upgrade\Site;
use Folklore\Upgrade\Upgrade;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `folklore:upgrade --check` on tests/fixture/upgrade-site, a 1.1 site that does what the
 * active 1.1 sites do.
 */
class UpgradeCheckTest extends TestCase
{
    public const SITE = __DIR__.'/../../fixture/upgrade-site';

    public function test_it_reports_the_modules_the_site_uses_and_that_are_off()
    {
        $this->turnModulesOff();

        $findings = $this->check(new ModulesCheck);

        $medias = $this->finding($findings, 'the `medias` module, which is off');
        $this->assertSame(Severity::Todo, $medias->severity);
        $this->assertContains('app/Entities/Image.php:5 (Folklore\\Entities\\Image)', $medias->locations);
        $this->assertSame(['config/auth.php:8 (the `repository` auth provider)'], $this->finding($findings, '`auth` module')->locations);
        $this->assertSame(['app/Http/Controllers/ExportController.php:5 (Folklore\\Contracts\\Services\\CustomerIo)'], $this->finding($findings, '`customerio` module')->locations);
        $this->assertContains('app/Models/Page.php:6 (Folklore\\Models\\Page)', $this->finding($findings, '`pages` module')->locations);
    }

    public function test_it_reports_the_commands_of_modules_that_deployment_and_build_files_run()
    {
        $this->turnModulesOff();

        $assets = $this->finding($this->check(new ModulesCheck), 'the `assets` module, which is off');

        // Not the commented `users:create` and `assets:view`, nor `assets:view-all`, nor the
        // command's name without `artisan` (`npm run assets:view`, a script, a comment)
        $this->assertSame(Severity::Todo, $assets->severity);
        $this->assertSame([
            'Envoy.blade.php:9 (the `assets:view` command)',
            'Envoy.blade.php:11 (the `assets:view` command)',
            'package.json:4 (the `assets:view` command)',
            '.github/workflows/build.yml:13 (the `assets:view` command)',
            '.github/workflows/build.yml:17 (the `assets:view` command)',
        ], $assets->locations);
    }

    public function test_deployment_files_are_read_whichever_paths_are_given()
    {
        $site = new Site(self::SITE, $this->app['config'], $this->app['db'], [self::SITE.'/missing']);

        $paths = array_map(fn ($file) => $file->path, $site->deploymentFiles());

        $this->assertEqualsCanonicalizing(['Envoy.blade.php', 'composer.json', 'package.json', '.github/workflows/build.yml'], $paths);
        $this->assertSame([], $site->files());
    }

    public function test_a_macro_that_the_site_defines_itself_needs_no_module()
    {
        $this->turnModulesOff();

        $http = $this->finding($this->check(new ModulesCheck), '`http` module');

        $this->assertSame([
            'resources/views/app.blade.php:1 (the `routeForReactRouter` URL macro)',
            'app/Http/Controllers/ExportController.php:16 (the `pixel` response macro)',
        ], $http->locations);
    }

    public function test_a_module_that_is_on_is_reported_as_used()
    {
        $medias = $this->finding($this->check(new ModulesCheck), '`medias` module');

        $this->assertSame(Severity::Info, $medias->severity);
    }

    public function test_it_reports_the_removed_modules_and_skips_comments()
    {
        $findings = $this->check(new RemovedModulesCheck);

        $this->assertSame(['app/Providers/AppServiceProvider.php:6 (Folklore\\Site)'], $this->finding($findings, 'site manager')->locations);
        $this->assertSame(Severity::Breaking, $findings[0]->severity);
        $this->assertNull($this->finding($findings, 'Contact', required: false));
    }

    public function test_it_reports_the_1x_routes_resolver_of_the_page_slug()
    {
        $resolver = $this->finding($this->check(new RemovedModulesCheck), '`PageSlug::setRoutesResolver()`');

        $this->assertSame(Severity::Todo, $resolver->severity);
        $this->assertSame(['app/Panneau/PanneauServiceProvider.php:16'], $resolver->locations);
        $this->assertStringContainsString('`site.pages.routes`', (string) $resolver->fix);
    }

    public function test_the_classes_of_the_panneau_plugin_are_not_reported_as_removed()
    {
        $findings = $this->check(new RemovedModulesCheck);

        // Not the line of `PageSlug`, which 2.0's plugin has
        $this->assertSame(['app/Panneau/PanneauServiceProvider.php:6 (Folklore\\Panneau)'], $this->finding($findings, 'Panneau 1.x\'s fields and resources')->locations);
        $this->assertNull($this->finding($findings, '`Blocks`, `Page` and `PageSlug`', required: false));
    }

    public function test_without_panneau_5_the_1x_fields_named_as_the_plugins_break()
    {
        $check = new RemovedModulesCheck(hasPanneau5: false);

        $fields = $this->finding($this->check($check), '`Blocks`, `Page` and `PageSlug`');

        $this->assertSame(Severity::Breaking, $fields->severity);
        $this->assertSame(['app/Panneau/PanneauServiceProvider.php:5 (Folklore\\Panneau\\Fields\\PageSlug)'], $fields->locations);
    }

    public function test_the_panneau_plugin_lists_every_class_of_its_directory()
    {
        $directory = realpath(__DIR__.'/../../../src/Folklore/Panneau');
        $this->assertNotFalse($directory);
        $classes = [];
        foreach ((new Filesystem)->allFiles($directory) as $file) {
            $classes[] = 'Folklore\\Panneau\\'.str_replace('/', '\\', substr($file->getRelativePathname(), 0, -4));
        }

        // A class of the plugin that the list misses is reported as removed 1.x code
        $this->assertEqualsCanonicalizing($classes, RemovedModulesCheck::PANNEAU_PLUGIN);

        // The classes of Panneau 1.x (the `v1.1` branch): those whose names the plugin takes
        // are the 1.x admin's without Panneau 5
        $legacy = [
            'Folklore\\Panneau\\Fields\\Block',
            'Folklore\\Panneau\\Fields\\Blocks',
            'Folklore\\Panneau\\Fields\\Page',
            'Folklore\\Panneau\\Fields\\PageSlug',
            'Folklore\\Panneau\\Fields\\PageSlugLocalized',
            'Folklore\\Panneau\\Resources\\BlockWithBlocks',
            'Folklore\\Panneau\\Resources\\Medias',
        ];
        $this->assertEqualsCanonicalizing(
            array_values(array_intersect($legacy, $classes)),
            [...RemovedModulesCheck::PANNEAU_1X_FIELDS, ...RemovedModulesCheck::PANNEAU_1X_RESOURCES],
        );
    }

    public function test_an_admin_on_the_panneau_plugin_is_not_reported_as_removed()
    {
        $files = [
            'app/Panneau/Resources/Pages.php' => "<?php\n\nnamespace App\\Panneau\\Resources;\n\nuse Folklore\\Panneau\\Resources\\Concerns\\EditsFields;\nuse Folklore\\Panneau\\Resources\\Pages as BasePages;\n\nclass Pages extends BasePages\n{\n    use EditsFields;\n}\n",
            'app/Providers/PanneauServiceProvider.php' => "<?php\n\nuse Folklore\\Panneau\\Fields\\Role;\nuse Folklore\\Panneau\\Policies\\MediaPolicy;\nuse Folklore\\Panneau\\Policies\\PagePolicy;\nuse Folklore\\Panneau\\Policies\\UserPolicy;\nuse Folklore\\Panneau\\Roles\\DefaultRoles;\nuse Folklore\\Panneau\\Roles\\UserRoleStore;\n",
            'config/panneau.php' => "<?php\n\nreturn ['resources' => [\n    \\Folklore\\Panneau\\Resources\\Medias::class,\n    \\Folklore\\Panneau\\Resources\\Users::class,\n    \\Folklore\\Panneau\\Resources\\BlockWithBlocks::class,\n]];\n",
        ];

        $findings = $this->checkFiles(new RemovedModulesCheck, $files);

        // Only the resource that 2.0 doesn't have
        $this->assertSame(['config/panneau.php:6 (Folklore\\Panneau)'], $this->finding($findings, 'Panneau 1.x\'s fields and resources')->locations);
        $this->assertNull($this->finding($findings, '`Medias` resource', required: false));

        // Without Panneau 5, `Resources\Medias` is the resource of the 1.x admin
        $check = new RemovedModulesCheck(hasPanneau5: false);
        $this->assertSame(
            ['config/panneau.php:4 (Folklore\\Panneau\\Resources\\Medias)'],
            $this->finding($this->checkFiles($check, $files), '`Medias` resource')->locations,
        );
    }

    public function test_the_contact_contracts_are_kept_for_customer_io()
    {
        $findings = $this->checkFiles(new RemovedModulesCheck, [
            'app/Entities/User.php' => "<?php\n\nuse Folklore\\Contracts\\Entities\\Contact;\nuse Folklore\\Contracts\\Entities\\Person;\n",
        ]);

        $this->assertSame([], array_merge(...array_map(fn (Finding $finding) => $finding->locations, $findings)));
        $this->assertTrue(is_subclass_of(Customer::class, Contact::class));
    }

    public function test_it_reports_the_removed_contactable_and_location_type_contracts()
    {
        $findings = $this->checkFiles(new RemovedModulesCheck, [
            'app/Entities/User.php' => "<?php\n\nuse Folklore\\Contracts\\Entities\\Contact;\n\nclass User implements Contact, \\Folklore\\Contracts\\Entities\\Contactable\n{\n}\n",
            'app/Entities/Place.php' => "<?php\n\nuse Folklore\\Contracts\\Services\\Google\\Places\\LocationType;\n\nclass Place implements LocationType\n{\n}\n",
        ]);

        $finding = $this->finding($findings, '`Contactable` and `LocationType`');
        $this->assertSame(Severity::Breaking, $finding->severity);
        $this->assertEqualsCanonicalizing([
            'app/Entities/Place.php:3 (Folklore\\Contracts\\Services\\Google\\Places\\LocationType)',
            'app/Entities/User.php:5 (Folklore\\Contracts\\Entities\\Contactable)',
        ], $finding->locations);
        $this->assertFalse(interface_exists('Folklore\\Contracts\\Entities\\Contactable'));
        $this->assertFalse(interface_exists('Folklore\\Contracts\\Services\\Google\\Places\\LocationType'));
    }

    public function test_the_csv_export_of_google_drive_needs_parsecsv()
    {
        $composer = ['composer.json' => '{"require": {"folklore/laravel-folklore": "^1.1"}}'];
        $sites = [
            'the contract' => ['app/Console/Import.php' => "<?php\n\nuse Folklore\\Contracts\\Services\\Google\\Drive;\n\nclass Import\n{\n    public function handle(Drive \$drive)\n    {\n        return \$drive->loadCsvFromSheetUrl('https://docs.google.com/spreadsheets/d/1');\n    }\n}\n"],
            'the call' => ['app/Console/Import.php' => "<?php\n\n\n\nclass Import\n{\n    public function handle()\n    {\n        return \$this->drive\n            ->loadCsvFromSheetUrl('https://docs.google.com/spreadsheets/d/1');\n    }\n}\n"],
        ];

        foreach ($sites as $name => $files) {
            $parsecsv = $this->finding($this->checkFiles(new PackagesCheck, [...$composer, ...$files]), '`parsecsv/php-parsecsv`');
            $this->assertSame(Severity::Todo, $parsecsv->severity, $name);
            $this->assertSame('composer require parsecsv/php-parsecsv:^1.3', $parsecsv->fix, $name);
            $this->assertContains($name === 'the call' ? 'app/Console/Import.php:10' : 'app/Console/Import.php:9', $parsecsv->locations, $name);
        }

        $required = ['composer.json' => '{"require": {"parsecsv/php-parsecsv": "^1.3"}}', ...$sites['the contract']];
        $this->assertNull($this->finding($this->checkFiles(new PackagesCheck, $required), '`parsecsv/php-parsecsv`', required: false));
    }

    public function test_it_reports_the_packages_the_site_no_longer_gets()
    {
        $this->turnModulesOff();

        $findings = $this->check(new PackagesCheck);
        $messages = array_map(fn (Finding $finding) => $finding->message, $findings);

        $this->assertNotNull($this->finding($findings, '`folklore/laravel-image`'));
        $this->assertNotNull($this->finding($findings, '`laravel/fortify`'));
        $this->assertStringContainsString('the view composers', $this->finding($findings, '`folklore/laravel-locale`')->message);
        $this->assertNull($this->finding($findings, '`folklore/laravel-mediatheque`', required: false), implode("\n", $messages));
    }

    public function test_it_reports_panneau_contracts_used_through_folklore()
    {
        $findings = $this->check(new PanneauContractsCheck);

        $resourceItem = $this->finding($findings, 'ResourceItem');
        $this->assertSame(['app/Repositories/Concerns/WritesReferences.php:5'], $resourceItem->locations);
        $this->assertStringContainsString('they keep `ResourceItem`, and its `use` is still reported, until the repository implements `Entities` instead.', (string) $resourceItem->fix);
        $this->assertSame(['app/Providers/AppServiceProvider.php:9'], $this->finding($findings, 'Contracts\\Repository`')->locations);
    }

    public function test_it_reports_plain_json_casts_over_json_data_cast()
    {
        $findings = $this->check(new JsonCodeCheck);

        $cast = $this->finding($findings, '`App\\Models\\Page` casts `data` with a plain `json` cast');
        $this->assertSame(['app/Models/Page.php:13'], $cast->locations);
        $this->assertNull($this->finding($findings, 'App\\Models\\Article', required: false));
    }

    public function test_it_reports_the_code_that_writes_references()
    {
        $writers = $this->finding($this->check(new JsonCodeCheck), 'writes `scheme://id` references itself');

        $this->assertSame(Severity::Todo, $writers->severity);
        $this->assertSame(['app/Repositories/Articles.php:28 ("media://{$)'], $writers->locations);
    }

    public function test_code_with_the_key_in_a_variable_may_build_urls_and_is_only_reported()
    {
        $variables = $this->finding($this->check(new JsonCodeCheck), 'with a key in a variable');

        // Not `$scheme.'://'.$host`
        $this->assertSame(Severity::Info, $variables->severity);
        $this->assertSame(["app/Repositories/Concerns/WritesReferences.php:13 (.'://'.)"], $variables->locations);
    }

    public function test_it_reports_the_pivot_syncs_of_the_classes_that_use_that_code()
    {
        $syncs = $this->finding($this->check(new JsonCodeCheck), 'Pivot syncs');

        // Not the syncs of a class that only imports the trait, nor `attach()`
        $this->assertSame(Severity::Info, $syncs->severity);
        $this->assertSame(['app/Repositories/Articles.php:22'], $syncs->locations);
    }

    public function test_it_reports_the_media_api_that_changes()
    {
        $findings = $this->check(new MediasCheck);

        $this->assertSame(['app/Models/Page.php:5'], $this->finding($findings, 'Support\\Traits\\HasMedias')->locations);
        $this->assertSame(['app/Entities/Image.php:13', 'config/image.php:4'], $this->finding($findings, '`image.sizes`')->locations);
        $this->assertSame(['app/Entities/Image.php:13'], $this->finding($findings, 'new ImageSize')->locations);
        $this->assertSame(['app/Entities/Image.php:23'], $this->finding($findings, 'getMetadatas')->locations);
        $this->assertSame(Severity::Deprecated, $this->finding($findings, 'setFilters')->severity);
    }

    public function test_it_reports_that_image_sizes_change_url_without_a_2x_image_route()
    {
        $finding = $this->finding($this->check(new MediasCheck), '`Route::image()`');

        $this->assertSame(Severity::Todo, $finding->severity);
        $this->assertSame(['app/Entities/Image.php:13', 'config/image.php:4', 'routes/images.php:5'], $finding->locations);
        $this->assertStringContainsString('`site.medias.image_urls` to `legacy`', (string) $finding->fix);
    }

    public function test_image_sizes_keep_their_url_in_the_legacy_mode()
    {
        config()->set('site.medias.image_urls', 'legacy');

        $this->assertNull($this->finding($this->check(new MediasCheck), 'the site has no 2.x image route', required: false));
    }

    public function test_the_legacy_mode_is_a_step_of_the_upgrade_with_what_is_left()
    {
        config()->set('site.medias.image_urls', 'legacy');
        config()->set('image.sizes', [['id' => 'thumbnail', 'width' => 200, 'height' => 200]]);
        config()->set('image.presets', ['small' => ['width' => 500]]);

        $findings = $this->check(new MediasCheck);
        $finding = $this->finding($findings, 'a step of the upgrade');

        $this->assertSame(Severity::Todo, $finding->severity);
        $this->assertStringContainsString('focal point', $finding->message);
        $this->assertStringContainsString('"Moving to presets"', (string) $finding->fix);
        $this->assertSame([
            'routes/images.php:5 (1.x URLs only: no `Route::image()`)',
            'routes/images.php:5 (a route named `image`, the name of `Route::image()`: name the 1.x route `image.legacy`)',
            'config/image.php:5 (the size `thumbnail`, without a preset)',
        ], $finding->locations);
        // The legacy finding says what is left of `image.sizes`
        $this->assertNull($this->finding($findings, 'Image sizes as `laravel-image` 1.x filters', required: false));
    }

    public function test_the_legacy_step_lists_the_media_fields_and_images_without_their_edits()
    {
        config()->set('site.medias.image_urls', 'legacy');
        config()->set('image.sizes', [
            ['id' => 'original'],
            ['id' => 'thumbnail', 'width' => 200, 'height' => 200, 'crop' => true],
            ['id' => 'large', 'maxWidth' => 1600],
        ]);
        config()->set('image.presets', ['thumbnail' => ['width' => 200, 'height' => 200, 'fit' => 'cover']]);

        $finding = $this->finding($this->checkFiles(new MediasCheck, [
            'config/site.php' => "<?php\n\nreturn [\n    'medias' => [\n        'image_urls' => 'legacy',\n    ],\n];\n",
            'config/image.php' => "<?php\n\nreturn [\n    'sizes' => [\n        ['id' => 'original'],\n        ['id' => 'thumbnail', 'width' => 200, 'height' => 200, 'crop' => true],\n        ['id' => 'large', 'maxWidth' => 1600],\n    ],\n];\n",
            'routes/images.php' => "<?php\n\nRoute::image();\nRoute::imageLegacy('{pattern}', ['as' => 'image.legacy']);\n",
            'app/Models/Film.php' => "<?php\n\nclass Film extends Model\n{\n    public function jsonDataSchema()\n    {\n        return Json::object([\n            'poster' => Json::media()->translatable(),\n            'image' => Json::media(transform: true),\n            'images' => Json::list(Json::media(\n                transform: true,\n            )),\n            'video' => Json::media(true),\n            'cover' => Json::media(transform: false),\n        ]);\n    }\n}\n",
            'app/Entities/Film.php' => "<?php\n\nnamespace App\\Entities;\n\nuse Folklore\\Entities\\Image as ImageEntity;\n\nclass Film\n{\n    public function poster()\n    {\n        return new ImageEntity(\$this->data['poster']);\n    }\n\n    public function image()\n    {\n        return ImageEntity::fromValue(\$this->data['image']);\n    }\n}\n",
            'app/Entities/Venue.php' => "<?php\n\nnamespace App\\Entities;\n\nclass Venue\n{\n    public function image()\n    {\n        return new \\Folklore\\Entities\\Image(\$this->data['image']);\n    }\n\n    public function map()\n    {\n        return new Image(\$this->data['map']);\n    }\n}\n",
        ]), 'a step of the upgrade');

        // Not `original`, which the front end falls back to, nor the fields that keep their edits
        $this->assertEqualsCanonicalizing([
            'config/site.php:5 (`legacy`)',
            'config/image.php:7 (the size `large`, without a preset)',
            'app/Entities/Film.php:11 (`new Image()`: `Image::fromValue()` reads the edits)',
            'app/Entities/Venue.php:9 (`new Image()`: `Image::fromValue()` reads the edits)',
            'app/Models/Film.php:8 (`Json::media()` without `transform: true`)',
            'app/Models/Film.php:14 (`Json::media()` without `transform: true`)',
        ], $finding->locations);
    }

    public function test_the_legacy_step_leaves_out_the_media_fields_that_hold_no_image()
    {
        config()->set('site.medias.image_urls', 'legacy');
        config()->set('image.sizes', []);

        $finding = $this->finding($this->checkFiles(new MediasCheck, [
            'config/site.php' => "<?php\n\nreturn [\n    'medias' => [\n        'image_urls' => 'legacy',\n    ],\n];\n",
            'routes/images.php' => "<?php\n\nRoute::image();\n",
            'app/Models/Film.php' => "<?php\n\nclass Film extends Model\n{\n    public function jsonDataSchema()\n    {\n        return Json::object([\n            'video' => Json::media(),\n            'trailer_video' => Json::media()->translatable(),\n            'files' => Json::list(Json::media()),\n            'subtitles' => Json::map(Json::media()),\n            'poster' => Json::media(),\n            'gallery' => Json::object(['video' => Json::string(), 'cover' => Json::media()]),\n        ]);\n    }\n}\n",
        ]), 'a step of the upgrade');

        $this->assertEqualsCanonicalizing([
            'config/site.php:5 (`legacy`)',
            'app/Models/Film.php:12 (`Json::media()` without `transform: true`)',
            'app/Models/Film.php:13 (`Json::media()` without `transform: true`)',
        ], $finding->locations);
    }

    public function test_the_legacy_step_reads_grouped_uses_and_routes_named_image_outside_routes()
    {
        config()->set('site.medias.image_urls', 'legacy');
        config()->set('image.sizes', []);

        $finding = $this->finding($this->checkFiles(new MediasCheck, [
            'config/site.php' => "<?php\n\nreturn [\n    'medias' => [\n        'image_urls' => 'legacy',\n    ],\n];\n",
            'routes/images.php' => "<?php\n\nRoute::image();\n",
            'app/Providers/RouteServiceProvider.php' => "<?php\n\nclass RouteServiceProvider\n{\n    public function boot()\n    {\n        Route::imageLegacy('{pattern}', [\n            'middleware' => [],\n            'as' => 'image',\n        ]);\n        Route::imageLegacy('{other}')->name('image');\n        Route::imageLegacy('{third}', ['as' => 'image.legacy']);\n    }\n}\n",
            'app/Entities/Film.php' => "<?php\n\nnamespace App\\Entities;\n\nuse Folklore\\Entities\\{ImageSize, Image as ImageEntity};\n\nclass Film\n{\n    public function poster()\n    {\n        return new ImageEntity(\$this->data['poster']);\n    }\n}\n",
            'app/Entities/Person.php' => "<?php\n\nnamespace App\\Entities;\n\nuse Folklore\\Entities\\{Image};\n\nclass Person\n{\n    public function photo()\n    {\n        return new Image(\$this->data['photo']);\n    }\n}\n",
        ]), 'a step of the upgrade');

        $this->assertEqualsCanonicalizing([
            'config/site.php:5 (`legacy`)',
            'app/Providers/RouteServiceProvider.php:9 (a route named `image`, the name of `Route::image()`: name the 1.x route `image.legacy`)',
            'app/Providers/RouteServiceProvider.php:11 (a route named `image`, the name of `Route::image()`: name the 1.x route `image.legacy`)',
            'app/Entities/Film.php:11 (`new Image()`: `Image::fromValue()` reads the edits)',
            'app/Entities/Person.php:11 (`new Image()`: `Image::fromValue()` reads the edits)',
        ], $finding->locations);
    }

    public function test_the_legacy_step_finds_every_1x_route_named_image()
    {
        config()->set('site.medias.image_urls', 'legacy');
        config()->set('image.sizes', []);

        $finding = $this->finding($this->checkFiles(new MediasCheck, [
            'config/site.php' => "<?php\n\nreturn [\n    'medias' => [\n        'image_urls' => 'legacy',\n    ],\n];\n",
            'routes/images.php' => "<?php\n\nRoute::image();\nRoute::group([], function (\$router) {\n    \$router->image(['as' => 'image', 'pattern' => '{p}']);\n});\nImage::routes();\nImage::routes(['as' => 'image.legacy']);\nRoute::imageLegacy('{q}', [\n    'filter' => fn () => 'a;b',\n    'as' => 'image',\n]);\n",
        ]), 'a step of the upgrade');

        $this->assertEqualsCanonicalizing([
            'config/site.php:5 (`legacy`)',
            'routes/images.php:5 (a route named `image`, the name of `Route::image()`: name the 1.x route `image.legacy`)',
            'routes/images.php:7 (a route named `image`, the name of `Route::image()`: name the 1.x route `image.legacy`)',
            'routes/images.php:11 (a route named `image`, the name of `Route::image()`: name the 1.x route `image.legacy`)',
        ], $finding->locations);
    }

    public function test_the_legacy_step_keeps_image_keys_and_points_at_the_size_not_a_filter()
    {
        config()->set('site.medias.image_urls', 'legacy');
        config()->set('image.sizes', [['id' => 'thumbnail', 'width' => 200, 'height' => 200]]);
        config()->set('image.presets', ['small' => ['width' => 500]]);

        $finding = $this->finding($this->checkFiles(new MediasCheck, [
            'config/site.php' => "<?php\n\nreturn [\n    'medias' => [\n        'image_urls' => 'legacy',\n    ],\n];\n",
            'config/image.php' => "<?php\n\nreturn [\n    'filters' => [\n        'thumbnail' => [\n            'width' => 100,\n        ],\n    ],\n    'sizes' => [\n        'thumbnail' => [\n            'width' => 200,\n        ],\n    ],\n];\n",
            'routes/images.php' => "<?php\n\nRoute::image();\n",
            'app/Models/Film.php' => "<?php\n\nclass Film extends Model\n{\n    public function jsonDataSchema()\n    {\n        return Json::object([\n            'cover_file' => Json::media(),\n            'video' => Json::media(),\n        ]);\n    }\n}\n",
        ]), 'a step of the upgrade');

        $this->assertEqualsCanonicalizing([
            'config/site.php:5 (`legacy`)',
            'config/image.php:10 (the size `thumbnail`, without a preset)',
            'app/Models/Film.php:8 (`Json::media()` without `transform: true`)',
        ], $finding->locations);
    }

    public function test_the_legacy_step_reports_sizes_read_as_presets_without_image_presets()
    {
        config()->set('site.medias.image_urls', 'legacy');
        config()->set('image.sizes', [['id' => 'thumbnail', 'width' => 200, 'height' => 200]]);
        config()->set('image.presets', []);

        $finding = $this->finding($this->check(new MediasCheck), 'a step of the upgrade');

        $this->assertContains('config/image.php:4 (no `image.presets`: laravel-image reads `image.sizes` as presets)', $finding->locations);
    }

    public function test_image_sizes_can_change_url_with_a_2x_image_route()
    {
        $site = sys_get_temp_dir().'/folklore-upgrade-site-'.bin2hex(random_bytes(4));
        (new Filesystem)->copyDirectory(self::SITE, $site);
        file_put_contents($site.'/routes/images.php', "<?php\n\nRoute::imageLegacy('{pattern}');\nRoute::image();\n");

        try {
            $findings = array_values([...(new MediasCheck)->check(new Site($site, $this->app['config'], $this->app['db']))]);
        } finally {
            (new Filesystem)->deleteDirectory($site);
        }

        $this->assertNull($this->finding($findings, '`Route::image()`', required: false));
        $this->assertNotNull($this->finding($findings, '`image.sizes`'));
    }

    public function test_the_1x_has_medias_is_deprecated_where_the_mediatheque_keeps_its_alias()
    {
        $kept = $this->finding($this->check($this->mediasCheck(keepsAlias: true)), 'Support\\Traits\\HasMedias');
        $gone = $this->finding($this->check($this->mediasCheck(keepsAlias: false)), 'Support\\Traits\\HasMedias');

        $this->assertSame(Severity::Deprecated, $kept->severity);
        $this->assertStringContainsString('deprecated alias', $kept->message);
        $this->assertSame(Severity::Breaking, $gone->severity);
        $this->assertStringContainsString('2.0.0-alpha.11', (string) $gone->fix);
        $this->assertSame($kept->locations, $gone->locations);
    }

    public function test_it_reports_media_resource_in_the_canonical_shape()
    {
        $this->assertNull($this->finding($this->check(new MediasCheck), 'is `canonical`', required: false));

        config()->set('site.medias.resource', 'canonical');
        $canonical = $this->finding($this->check(new MediasCheck), 'is `canonical`');

        $this->assertSame(Severity::Todo, $canonical->severity);
        $this->assertSame(['app/Http/Resources/ImageResource.php:5'], $canonical->locations);
    }

    public function test_it_reports_subclasses_of_media_resource_that_break()
    {
        $findings = $this->check(new MediasCheck);

        $this->assertSame(['app/Http/Resources/ImageResource.php:9'], $this->finding($findings, 'without types')->locations);
        // Not its own methods, nor those of 1.1's resource and of JsonResource
        $this->assertSame([
            'app/Http/Resources/ImageResource.php:12',
            'app/Http/Resources/ImageResource.php:13',
            'app/Http/Resources/ImageResource.php:14',
        ], $this->finding($findings, 'calls the entity through the resource')->locations);
    }

    public function test_a_line_that_the_rector_rule_fixed_is_not_reported_again()
    {
        $findings = $this->checkFiles(new MediasCheck, [
            'app/Http/Resources/MediaResource.php' => <<<'PHP'
                <?php

                use Folklore\Http\Resources\MediaResource as FolkloreMediaResource;
                use Illuminate\Http\Request;

                class MediaResource extends FolkloreMediaResource
                {
                    public function toArray(Request $request): array
                    {
                        return array_merge(
                            parent::toArray($request),
                            ['panneauUrl' => route('medias.show', ['id' => $this->entity()->id()])],
                            ['preview' => new FolkloreMediaResource($this->entity())],
                            ['type' => $this->type()],
                        );
                    }
                }
                PHP,
        ]);

        // Not `$this->entity()->id()` nor `$this->entity()`, which the fix writes
        $this->assertSame(['app/Http/Resources/MediaResource.php:14'], $this->finding($findings, 'calls the entity through the resource')->locations);
        $this->assertNull($this->finding($findings, 'parent::toArray()', required: false));
    }

    public function test_it_reports_a_media_resource_that_gives_its_parent_something_else_than_the_request()
    {
        $resource = fn (string $signature, string $argument) => [
            'app/Http/Resources/MediaResource.php' => "<?php\n\nuse Folklore\\Http\\Resources\\MediaResource as FolkloreMediaResource;\n\nclass MediaResource extends FolkloreMediaResource\n{\n    public function toArray({$signature})\n    {\n        return array_merge(\n            parent::toArray({$argument}),\n            [],\n        );\n    }\n}\n",
        ];

        foreach (['$request' => '$this', 'Request $request' => '$this', '$r' => '$request', '$request' => ''] as $signature => $argument) {
            $finding = $this->finding($this->checkFiles(new MediasCheck, $resource($signature, $argument)), '`parent::toArray()` with something else than the request');
            $this->assertSame(Severity::Breaking, $finding->severity);
            $this->assertSame(['app/Http/Resources/MediaResource.php:10'], $finding->locations);
            $this->assertStringContainsString('Pass the request', (string) $finding->fix);
        }
        foreach (['$request' => '$request', '\\Illuminate\\Http\\Request $r' => ' $r '] as $signature => $argument) {
            $this->assertNull($this->finding($this->checkFiles(new MediasCheck, $resource($signature, $argument)), 'parent::toArray()', required: false));
        }
    }

    public function test_an_image_size_made_with_the_name_of_a_size_is_not_reported()
    {
        $findings = $this->checkFiles(new MediasCheck, [
            'app/Entities/Image.php' => <<<'PHP'
                <?php

                use Folklore\Entities\Image as BaseImage;
                use Folklore\Entities\ImageSize;

                class Image extends BaseImage
                {
                    public function sizes()
                    {
                        return [
                            new ImageSize($this, $filter['id'], $format),
                            new ImageSize($this, $size->name),
                            new ImageSize($this, $size->id(), $format),
                            new ImageSize($this, $filter, $format),
                            new ImageSize($this, ['width' => 100], $format),
                            new ImageSize($this, $sizes['large'], $format),
                        ];
                    }
                }
                PHP,
        ]);

        // The name of a size is what 2.0 takes; filters, in an array or a variable, are not
        $this->assertSame([
            'app/Entities/Image.php:14',
            'app/Entities/Image.php:15',
            'app/Entities/Image.php:16',
        ], $this->finding($findings, 'new ImageSize')->locations);
    }

    public function test_set_filters_is_only_reported_where_the_images_of_folklore_are()
    {
        $findings = $this->checkFiles(new MediasCheck, [
            'app/Console/SearchConsole.php' => "<?php\n\nuse Google\\Service\\SearchConsole\\ApiDimensionFilterGroup;\n\n\$group = new ApiDimensionFilterGroup;\n\$group->setFilters([\$filter]);\n",
            'app/Entities/Image.php' => "<?php\n\nuse Folklore\\Entities\\Image as BaseImage;\n\nclass Image extends BaseImage\n{\n    public function thumbnail()\n    {\n        return \$this->setFilters(['thumbnail']);\n    }\n}\n",
            'app/Http/Controllers/ImagesController.php' => "<?php\n\nuse Folklore\\Contracts\\Entities\\Image;\n\nfn (Image \$image) => \$image->setFilters(['large']);\n",
            'resources/views/image.blade.php' => "<img src=\"{{ \$image->setFilters(['large'])->url() }}\">\n",
        ]);

        $this->assertSame([
            'app/Entities/Image.php:9',
            'app/Http/Controllers/ImagesController.php:5',
            'resources/views/image.blade.php:1',
        ], $this->finding($findings, 'setFilters')->locations);
    }

    public function test_a_model_that_is_a_fatal_error_is_reported_without_stopping_the_check()
    {
        $site = new Site(self::SITE, $this->app['config'], $this->app['db'], [__DIR__.'/Fixtures']);

        $findings = array_values([...(new StoredReferencesCheck)->check($site)]);

        $broken = $this->finding($findings, BrokenModel::class.'` doesn\'t load in 2.0');
        $this->assertSame(Severity::Todo, $broken->severity);
        $this->assertStringContainsString('getKeyName', $broken->message);
        $this->assertFalse(class_exists(BrokenModel::class, false));
    }

    public function test_it_reports_the_deprecated_api()
    {
        $findings = $this->check(new DeprecatedApiCheck);

        $this->assertSame(['app/Repositories/Articles.php:17'], $this->finding($findings, 'JsonDataCast::macro')->locations);
        $this->assertSame(['app/Repositories/Articles.php:13'], $this->finding($findings, '$jsonAttributeName')->locations);
        $this->assertSame(['app/Repositories/Tags.php:16'], $this->finding($findings, 'setGlobalQuery')->locations);
    }

    public function test_it_reports_the_paths_and_keys_of_references_in_plain_json()
    {
        [$media] = $this->seedReferences();

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $plain = $this->finding($findings, LegacyArticle::class.'::data` holds references');
        $this->assertSame(Severity::Todo, $plain->severity);
        $this->assertSame([
            'data.blocks.*.block → block:// (1)',
            'data.cover → media:// (1)',
            'data.gallery.* → medias:// (2)',
        ], $plain->locations);
    }

    public function test_media_references_by_id_under_the_media_key_break()
    {
        $this->seedReferences();

        $media = $this->finding($this->check(new StoredReferencesCheck, [LegacyArticle::class]), 'The 1 `media://` identifiers read are integers');

        $this->assertSame(Severity::Breaking, $media->severity);
        $this->assertStringContainsString('which look like ids', $media->message);
        $this->assertSame('No model casts their columns with `JsonDataCast`: rewrite them to uids with the mediatheque (2.0.0-alpha.19 or later): `php artisan mediatheque:upgrade --references=upgrade_legacy_articles.data --reference-key=media`. `--reference-key=media` leaves the `medias://` references as they are, which the site reads by id.', $media->fix);
    }

    public function test_media_references_by_id_break_beside_references_by_uid()
    {
        // #227: a rewrite that stopped partway leaves ids beside uids of existing media
        [$one, $two] = $this->media(['One', 'Two']);
        $this->legacyArticles(['media://'.$one->getKey(), 'media://'.$two->uid]);

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $ids = $this->finding($findings, '1 of the 2 `media://` identifiers read are integers');
        $this->assertSame(Severity::Breaking, $ids->severity);
        $this->assertStringContainsString('which look like ids', $ids->message);
        $this->assertSame([LegacyArticle::class.'::data'], $ids->locations);
        $this->assertNull($this->finding($findings, 'match nothing', required: false));
        $this->assertNull($this->finding($findings, 'None of the', required: false));
    }

    public function test_references_to_deleted_media_are_reported_apart_from_the_ids()
    {
        [$one, $two] = $this->media(['One', 'Two']);
        $this->legacyArticles(['media://'.$one->getKey(), 'media://'.$two->uid, 'media://deleted-media-uid']);

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $this->assertSame(Severity::Breaking, $this->finding($findings, '1 of the 3 `media://` identifiers read are integers')->severity);
        $deleted = $this->finding($findings, '1 of the 2 `media://` identifiers read that aren\'t integers match nothing in `'.Media::class.'` by `uid`: references to deleted rows');
        $this->assertSame(Severity::Info, $deleted->severity);
        $this->assertSame([LegacyArticle::class.'::data'], $deleted->locations);
    }

    public function test_media_references_by_id_break_before_the_mediatheque_is_upgraded()
    {
        // A 1.x media table, without the uid that 2.0 reads `media://` by
        Schema::create((new Media)->getTable(), function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->string('name');
        });
        Schema::create('upgrade_legacy_articles', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
        });
        DB::table((new Media)->getTable())->insert(['type' => 'image', 'name' => 'One']);
        DB::table('upgrade_legacy_articles')->insert(['data' => json_encode(['cover' => 'media://1'])]);

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $upgrade = $this->finding($findings, 'has no `uid` column yet');
        $this->assertSame(Severity::Todo, $upgrade->severity);
        $this->assertStringContainsString('`php artisan mediatheque:install --upgrade`, `php artisan migrate`, `php artisan mediatheque:upgrade`', (string) $upgrade->fix);
        $ids = $this->finding($findings, 'The 1 `media://` identifiers read are integers');
        $this->assertSame(Severity::Breaking, $ids->severity);
        $this->assertStringContainsString('`php artisan mediatheque:upgrade --references=upgrade_legacy_articles.data --reference-key=media`', (string) $ids->fix);
        $this->assertSame([LegacyArticle::class.'::data'], $ids->locations);
        $this->assertNull($this->finding($findings, 'could not be looked up in `'.Media::class.'`: ', required: false));
    }

    public function test_media_references_by_id_break_when_the_mediatheque_is_not_installed()
    {
        $this->legacyArticles(['media://1']);

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $table = $this->finding($findings, 'The table `'.(new Media)->getTable().'` doesn\'t exist: the mediatheque isn\'t installed');
        $this->assertSame(Severity::Todo, $table->severity);
        $this->assertStringContainsString('`php artisan mediatheque:install`', (string) $table->fix);
        $this->assertNull($this->finding($findings, 'has no `uid` column', required: false));
        $this->assertSame(Severity::Breaking, $this->finding($findings, 'The 1 `media://` identifiers read are integers')->severity);
    }

    public function test_references_to_a_model_without_its_table_or_its_column_are_not_looked_up()
    {
        $this->legacyArticles(['thing://2', 'thing://abc']);
        JsonData::map(['thing' => [CastArticle::class, 'uid']]);

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $table = $this->finding($findings, 'The table `upgrade_cast_articles` doesn\'t exist, so the identifiers of `thing://`');
        $this->assertSame(Severity::Todo, $table->severity);
        $this->assertSame('Map `thing` to the model and column its identifiers are, or create the table.', $table->fix);
        // The integers of a sample that has other identifiers too
        $ids = $this->finding($findings, '1 of the 2 `thing://` identifiers read are integers');
        $this->assertSame(Severity::Breaking, $ids->severity);
        $this->assertSame([LegacyArticle::class.'::data'], $ids->locations);

        Schema::create('upgrade_cast_articles', function (Blueprint $table) {
            $table->id();
        });

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $column = $this->finding($findings, '`upgrade_cast_articles` has no `uid` column, so the identifiers of `thing://` could not be looked up in `'.CastArticle::class.'`, which 2.0 maps `thing` to.');
        $this->assertSame(Severity::Todo, $column->severity);
        $this->assertSame(Severity::Breaking, $this->finding($findings, '1 of the 2 `thing://` identifiers read are integers')->severity);
    }

    public function test_integer_references_break_when_they_cant_be_looked_up()
    {
        $this->legacyArticles(['thing://2']);
        JsonData::map(['thing' => [UnreadableModel::class, 'uid']]);

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $this->assertSame(Severity::Info, $this->finding($findings, 'The identifiers of `thing://` could not be looked up in `'.UnreadableModel::class.'`: ')->severity);
        $this->assertSame(Severity::Breaking, $this->finding($findings, 'The 1 `thing://` identifiers read are integers')->severity);
    }

    public function test_media_keys_are_checked_as_the_medias_module_will_map_them()
    {
        $this->seedReferences();
        JsonData::flush();
        config()->set('site.modules.medias', false);

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class]);

        $this->assertSame(Severity::Breaking, $this->finding($findings, '`media://` identifiers')->severity);
        $this->assertNull($this->finding($findings, '`medias://`', required: false));
    }

    public function test_unmapped_keys_fall_back_to_a_relation_of_the_same_name()
    {
        $this->seedReferences();

        $findings = $this->check(new StoredReferencesCheck, [LegacyArticle::class, CastArticle::class]);

        $this->assertSame(Severity::Info, $this->finding($findings, CastArticle::class.'::data` is cast with `JsonDataCast`')->severity);
        $this->assertSame(Severity::Info, $this->finding($findings, '`tag://` isn\'t mapped')->severity);
        $this->assertSame(Severity::Todo, $this->finding($findings, '`thing://` isn\'t mapped')->severity);
        $this->assertSame(Severity::Todo, $this->finding($findings, '`block://` isn\'t mapped')->severity);
    }

    public function test_medias_references_need_the_medias_reference_key()
    {
        $this->seedReferences();
        config()->set('site.medias.reference_key', 'media');

        $key = $this->finding($this->check(new StoredReferencesCheck, [LegacyArticle::class]), 'stores `medias://` references');

        $this->assertSame(Severity::Todo, $key->severity);
    }

    public function test_strings_at_paths_that_the_cast_doesnt_declare_dont_break()
    {
        // #201: a document of an external format, with `media://` strings of its own
        $this->documentArticles(fn (Media $media) => [
            'thumbnail' => 'media://'.$media->uid,
            'document' => [
                'medias' => [['id' => '1', 'src' => 'media://1'], ['id' => '2', 'src' => 'media://2']],
                'body' => [['type' => 'image', 'media' => 'media://2'], ['type' => 'file', 'file' => 'medias://3']],
            ],
        ]);
        config()->set('site.medias.reference_key', 'media');

        $findings = $this->check(new StoredReferencesCheck, [DocumentArticle::class]);

        $this->assertSame([], array_values(array_filter($findings, fn (Finding $finding) => $finding->severity === Severity::Breaking)));
        $this->assertNull($this->finding($findings, 'stores `medias://` references', required: false));
        foreach ($findings as $finding) {
            $this->assertStringNotContainsString('rewrite-references --', (string) $finding->fix);
        }
        $declared = $this->finding($findings, DocumentArticle::class.'::data` is cast with `JsonDataCast` and holds references');
        $this->assertSame(['data.thumbnail → media:// (1)'], $declared->locations);
        $undeclared = $this->finding($findings, DocumentArticle::class.'::data` holds strings that look like references at paths it doesn\'t declare, besides those it declares');
        $this->assertSame(Severity::Info, $undeclared->severity);
        $this->assertStringContainsString('`json-data:rewrite-references` leaves them as they are', $undeclared->message);
        $this->assertSame([
            'data.document.body.*.file → medias:// (1)',
            'data.document.body.*.media → media:// (1)',
            'data.document.medias.*.src → media:// (2)',
        ], $undeclared->locations);
        $this->assertArrayNotHasKey('medias', (new StoredReferencesCheck)->keys(new Site(self::SITE, $this->app['config'], $this->app['db'], Site::PATHS, [DocumentArticle::class])));
    }

    public function test_references_by_id_at_a_declared_path_still_break_beside_undeclared_strings()
    {
        $this->documentArticles(fn (Media $media) => [
            'thumbnail' => 'media://'.$media->getKey(),
            'document' => ['medias' => [['src' => 'media://9001'], ['src' => 'media://9002']]],
        ]);

        $findings = $this->check(new StoredReferencesCheck, [DocumentArticle::class]);

        // Only the identifier at the declared path is counted
        $byId = $this->finding($findings, 'The 1 `media://` identifiers read are integers');
        $this->assertSame(Severity::Breaking, $byId->severity);
        $this->assertStringContainsString('which look like ids', $byId->message);
        $this->assertSame('Rewrite them to uids once the mediatheque is upgraded: `php artisan json-data:rewrite-references --from=media --from-column=id --to=media`.', $byId->fix);
        $this->assertSame([DocumentArticle::class.'::data'], $byId->locations);
        $this->assertSame(['data.document.medias.*.src → media:// (2)'], $this->finding($findings, 'at paths it doesn\'t declare')->locations);
    }

    public function test_media_references_by_id_get_the_rewrite_of_each_kind_of_column()
    {
        // #231: `json-data:rewrite-references` reads the columns cast with `JsonDataCast`
        // only, and `mediatheque:upgrade --references` refuses them
        [$media] = $this->documentArticles(fn (Media $media) => ['thumbnail' => 'media://'.$media->getKey()]);
        $this->legacyArticles(['media://'.$media->getKey()]);

        $byId = $this->finding($this->check(new StoredReferencesCheck, [DocumentArticle::class, LegacyArticle::class]), 'The 1 `media://` identifiers read are integers');

        $this->assertSame(Severity::Breaking, $byId->severity);
        $this->assertSame(
            'In the columns cast with `JsonDataCast`, rewrite them to uids once the mediatheque is upgraded: `php artisan json-data:rewrite-references --from=media --from-column=id --to=media`.'
            .' In the columns no model casts with `JsonDataCast`, rewrite them to uids with the mediatheque (2.0.0-alpha.19 or later): `php artisan mediatheque:upgrade --references=upgrade_legacy_articles.data --reference-key=media`.'
            .' `--reference-key=media` leaves the `medias://` references as they are, which the site reads by id.',
            $byId->fix,
        );
        $this->assertSame([DocumentArticle::class.'::data', LegacyArticle::class.'::data'], $byId->locations);
    }

    public function test_the_rewrite_of_references_leaves_the_strings_at_undeclared_paths()
    {
        [$media] = $this->documentArticles(fn (Media $media) => [
            'thumbnail' => 'media://'.$media->uid,
            'document' => ['medias' => [['src' => 'media://'.$media->uid]]],
        ]);

        $this->artisan('json-data:rewrite-references', ['--from' => 'media', '--to' => 'medias', '--model' => [DocumentArticle::class]])
            ->assertSuccessful();

        // MySQL reorders the keys of a JSON column
        $this->assertEquals([
            'thumbnail' => 'medias://'.$media->getKey(),
            'document' => ['medias' => [['src' => 'media://'.$media->uid]]],
        ], json_decode((string) DB::table('upgrade_document_articles')->value('data'), true));
    }

    public function test_strings_of_a_cast_column_without_declarations_are_reported_as_undeclared()
    {
        Schema::create('upgrade_undeclared_articles', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
        });
        DB::table('upgrade_undeclared_articles')->insert(['data' => json_encode(['cover' => 'media://12'])]);

        $findings = $this->check(new StoredReferencesCheck, [UndeclaredArticle::class]);

        $undeclared = $this->finding($findings, UndeclaredArticle::class.'::data` is cast with `JsonDataCast` but declares no reference path');
        $this->assertSame(Severity::Info, $undeclared->severity);
        $this->assertSame(['data.cover → media:// (1)'], $undeclared->locations);
        $this->assertStringContainsString('declare these paths', (string) $undeclared->fix);
        $this->assertNull($this->finding($findings, '`media://` identifiers', required: false));
    }

    public function test_references_in_the_blocks_of_a_union_are_declared()
    {
        config()->set('site.blocks.types', ['text' => TextBlock::class, 'quote' => QuoteBlock::class, 'stack' => StackBlock::class]);
        config()->set('site.blocks.depth', 2);
        config()->set('site.medias.reference_key', 'media');
        $this->migrateMediatheque();
        $media = new Media;
        $media->forceFill(['type' => 'image', 'name' => 'One', 'status' => 'ready', 'visibility' => 'public'])->save();
        $reference = 'media://'.$media->uid;
        Schema::create('upgrade_blocks_articles', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
        });
        DB::table('upgrade_blocks_articles')->insert(['data' => json_encode([
            'cover' => $reference,
            'blocks' => [
                ['id' => 'one', 'type' => 'text', 'body' => 'First', 'image' => $reference],
                ['id' => 'two', 'type' => 'quote', 'quote' => 'Second', 'image' => $reference],
                ['id' => 'three', 'type' => 'stack', 'blocks' => [
                    ['id' => 'four', 'type' => 'quote', 'image' => $reference],
                    ['id' => 'five', 'type' => 'text', 'image' => $reference],
                ]],
            ],
        ])]);

        $findings = $this->check(new StoredReferencesCheck, [BlocksArticle::class]);

        $this->assertSame([
            'data.blocks.*.blocks.*.image → media:// (2)',
            'data.blocks.*.image → media:// (2)',
            'data.cover → media:// (1)',
        ], $this->finding($findings, BlocksArticle::class.'::data` is cast with `JsonDataCast` and holds references')->locations);
        $this->assertNull($this->finding($findings, 'at paths it doesn\'t declare', required: false));
        $this->assertNull($this->finding($findings, 'declares no reference path', required: false));
        $this->assertSame([], array_values(array_filter($findings, fn (Finding $finding) => $finding->severity !== Severity::Info)));
        $this->assertSame(
            ['media' => [BlocksArticle::class.'::data']],
            (new StoredReferencesCheck)->keys(new Site(self::SITE, $this->app['config'], $this->app['db'], Site::PATHS, [BlocksArticle::class])),
        );
    }

    public function test_a_reference_of_a_variant_is_declared_for_the_objects_of_that_variant_only()
    {
        // #246: `blocks.*.image` applies when `blocks.*` is of a type that has an image; a
        // stack has none, so a string at its `image` isn't a declared reference
        config()->set('site.blocks.types', ['text' => TextBlock::class, 'stack' => StackBlock::class]);
        config()->set('site.blocks.depth', 2);
        config()->set('site.medias.reference_key', 'media');
        $this->migrateMediatheque();
        $media = new Media;
        $media->forceFill(['type' => 'image', 'name' => 'One', 'status' => 'ready', 'visibility' => 'public'])->save();
        $reference = 'media://'.$media->uid;
        Schema::create('upgrade_blocks_articles', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
        });
        DB::table('upgrade_blocks_articles')->insert(['data' => json_encode([
            'blocks' => [
                ['id' => 'one', 'type' => 'text', 'body' => 'First', 'image' => $reference],
                ['id' => 'two', 'type' => 'stack', 'image' => $reference, 'blocks' => []],
            ],
        ])]);

        $findings = $this->check(new StoredReferencesCheck, [BlocksArticle::class]);

        $this->assertSame(
            ['data.blocks.*.image → media:// (1)'],
            $this->finding($findings, BlocksArticle::class.'::data` is cast with `JsonDataCast` and holds references')->locations,
        );
        $this->assertSame(
            ['data.blocks.*.image → media:// (1)'],
            $this->finding($findings, BlocksArticle::class.'::data` holds strings that look like references at paths it doesn\'t declare')->locations,
        );
    }

    public function test_stored_references_are_read_by_key_in_chunks_up_to_the_limit()
    {
        $this->legacyArticles([]);
        $rows = Upgrade::CHUNK * 2 + 10;
        DB::table('upgrade_legacy_articles')->insert(array_map(
            fn (int $index) => ['data' => json_encode(['cover' => 'thing://'.$index])],
            range(1, $rows),
        ));
        // Rows without data are not counted against the limit
        DB::table('upgrade_legacy_articles')->insert(['data' => null]);
        JsonData::map(['thing' => [CastArticle::class, 'uid']]);
        $check = new StoredReferencesCheck;
        $read = function (int $limit) use ($check): array {
            $site = new Site(self::SITE, $this->app['config'], $this->app['db'], Site::PATHS, [LegacyArticle::class], $limit);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $finding = $this->finding(array_values([...$check->check($site)]), LegacyArticle::class.'::data` holds references');
            $selects = array_values(array_filter(
                array_column(DB::getQueryLog(), 'query'),
                fn (string $query) => str_contains($query, 'upgrade_legacy_articles'),
            ));
            DB::disableQueryLog();

            return [$finding->locations, $selects];
        };

        // A limit of 0 reads every row, a chunk at a time
        [$locations, $selects] = $read(0);
        $this->assertSame(["data.cover → thing:// ({$rows})"], $locations);
        $this->assertCount(3, $selects);
        foreach ($selects as $select) {
            $this->assertStringContainsString('limit '.Upgrade::CHUNK, $select);
        }

        // A limit stops after that many rows in key order, across chunks
        [$locations] = $read(Upgrade::CHUNK + 1);
        $this->assertSame(['data.cover → thing:// ('.(Upgrade::CHUNK + 1).')'], $locations);

        // A limit under a chunk reads one chunk of that size
        [$locations, $selects] = $read(3);
        $this->assertSame(['data.cover → thing:// (3)'], $locations);
        $this->assertCount(1, $selects);
        $this->assertStringContainsString('limit 3', $selects[0]);
    }

    public function test_it_reports_the_blocks_to_convert()
    {
        Schema::create('blocks_pivot', function (Blueprint $table) {
            $table->unsignedBigInteger('block_id');
            $table->morphs('blockable');
        });
        DB::table('blocks_pivot')->insert([
            ['block_id' => 1, 'blockable_type' => 'page', 'blockable_id' => 1],
            ['block_id' => 2, 'blockable_type' => 'page', 'blockable_id' => 1],
        ]);

        $blocks = $this->finding($this->check(new BlocksCheck), '`blocks_pivot` links 2 blocks');

        $this->assertSame(Severity::Todo, $blocks->severity);
    }

    public function test_the_command_reports_and_fails_when_the_site_has_to_act()
    {
        $this->artisan('folklore:upgrade', ['--check' => true, '--path' => [self::SITE.'/app', self::SITE.'/config']])
            ->expectsOutputToContain('BREAKING')
            ->expectsOutputToContain('Panneau contracts')
            ->assertExitCode(1);
    }

    public function test_the_command_prints_json()
    {
        $this->artisan('folklore:upgrade', ['--check' => true, '--json' => true, '--path' => [self::SITE.'/app']])
            ->expectsOutputToContain('"severity": "breaking"')
            ->assertExitCode(1);
    }

    public function test_the_command_passes_a_site_with_nothing_to_do()
    {
        $this->turnModulesOff();

        $this->artisan('folklore:upgrade', ['--check' => true, '--path' => [self::SITE.'/missing']])
            ->assertExitCode(0);
    }

    public function test_the_command_warns_about_models_it_skips()
    {
        $this->artisan('folklore:upgrade', ['--check' => true, '--path' => [self::SITE.'/missing'], '--model' => [BrokenModel::class, Site::class]])
            ->expectsOutputToContain("doesn't load, and is skipped")
            ->expectsOutputToContain('is not an Eloquent model, and is skipped');
    }

    /**
     * The mediatheque's tables, with a media for each name.
     *
     * @param  list<string>  $names
     * @return list<Media>
     */
    private function media(array $names): array
    {
        $this->migrateMediatheque();

        return array_map(function (string $name) {
            $media = new Media;
            $media->forceFill(['type' => 'image', 'name' => $name, 'status' => 'ready', 'visibility' => 'public'])->save();

            return $media;
        }, $names);
    }

    /**
     * The table of `LegacyArticle`, with a row for each reference.
     *
     * @param  list<string>  $references
     */
    private function legacyArticles(array $references): void
    {
        Schema::create('upgrade_legacy_articles', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
        });
        foreach ($references as $reference) {
            DB::table('upgrade_legacy_articles')->insert(['data' => json_encode(['cover' => $reference])]);
        }
    }

    /**
     * The table of `DocumentArticle`, with a row of the data made for a media.
     *
     * @param  callable(Media): array<string, mixed>  $data
     * @return list<Media>
     */
    private function documentArticles(callable $data): array
    {
        $this->migrateMediatheque();
        $media = new Media;
        $media->forceFill(['type' => 'image', 'name' => 'One', 'status' => 'ready', 'visibility' => 'public'])->save();
        Schema::create('upgrade_document_articles', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
        });
        DB::table('upgrade_document_articles')->insert(['data' => json_encode($data($media))]);

        return [$media];
    }

    /**
     * @return list<Media>
     */
    private function seedReferences(): array
    {
        $this->migrateMediatheque();
        $media = [];
        foreach (['One', 'Two'] as $name) {
            $model = new Media;
            $model->forceFill(['type' => 'image', 'name' => $name, 'status' => 'ready', 'visibility' => 'public'])->save();
            $media[] = $model;
        }

        Schema::create('upgrade_legacy_articles', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
        });
        Schema::create('upgrade_cast_articles', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
        });

        DB::table('upgrade_legacy_articles')->insert([
            'data' => json_encode([
                'cover' => 'media://'.$media[0]->getKey(),
                'gallery' => ['medias://'.$media[0]->getKey(), 'medias://'.$media[1]->getKey()],
                'link' => 'https://example.com',
                'blocks' => [['block' => 'block://3']],
            ]),
        ]);
        DB::table('upgrade_legacy_articles')->insert(['data' => null]);
        DB::table('upgrade_cast_articles')->insert([
            'data' => json_encode(['tag' => 'tag://5', 'thing' => 'thing://2']),
        ]);

        return $media;
    }

    /**
     * The medias check, with or without the alias of the 1.x `HasMedias` in the
     * mediatheque (2.0.0-alpha.11 and later), whichever one is installed.
     */
    private function mediasCheck(bool $keepsAlias): MediasCheck
    {
        return new MediasCheck(keepsLegacyHasMedias: $keepsAlias);
    }

    private function turnModulesOff(): void
    {
        foreach (array_keys(ServiceProvider::MODULES) as $module) {
            config()->set('site.modules.'.$module, false);
        }
    }

    /**
     * @param  list<class-string<Model>>  $models
     * @return list<Finding>
     */
    private function check(Check $check, array $models = []): array
    {
        $site = new Site(self::SITE, $this->app['config'], $this->app['db'], Site::PATHS, $models);

        return array_values([...$check->check($site)]);
    }

    /**
     * The findings of a check on a site made of the given files, by path.
     *
     * @param  array<string, string>  $files
     * @return list<Finding>
     */
    private function checkFiles(Check $check, array $files): array
    {
        $filesystem = new Filesystem;
        $site = sys_get_temp_dir().'/folklore-upgrade-site-'.bin2hex(random_bytes(4));
        foreach ($files as $path => $contents) {
            $filesystem->ensureDirectoryExists(dirname($site.'/'.$path));
            file_put_contents($site.'/'.$path, $contents);
        }

        try {
            return array_values([...$check->check(new Site($site, $this->app['config'], $this->app['db']))]);
        } finally {
            $filesystem->deleteDirectory($site);
        }
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function finding(array $findings, string $message, bool $required = true): ?Finding
    {
        foreach ($findings as $finding) {
            if (str_contains($finding->message, $message)) {
                return $finding;
            }
        }
        if ($required) {
            $this->fail("No finding says [{$message}]: ".implode(' | ', array_map(fn (Finding $finding) => $finding->message, $findings)));
        }

        return null;
    }
}
