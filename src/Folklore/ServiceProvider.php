<?php

namespace Folklore;

use Closure;
use Exception;
use Folklore\Broadcasters\PubNubBroadcaster;
use Folklore\Console\AssetsViewCommand;
use Folklore\Console\DaemonRestartCommand;
use Folklore\Console\EntityContractMakeCommand;
use Folklore\Console\EntityMakeCommand;
use Folklore\Console\EntityModelMakeCommand;
use Folklore\Console\InstallCommand;
use Folklore\Console\PubSubHubbubSubscribe;
use Folklore\Console\PubSubHubbubUnsubscribe;
use Folklore\Console\RepositoryContractMakeCommand;
use Folklore\Console\RepositoryMakeCommand;
use Folklore\Console\UpgradeCommand;
use Folklore\Console\UsersCreateCommand;
use Folklore\Contracts\Entities\Entity;
use Folklore\Contracts\Entities\HasModel;
use Folklore\Contracts\Entities\ToEntity;
use Folklore\Contracts\Services\CustomerIo;
use Folklore\Contracts\Services\PubSubHubbub\Factory;
use Folklore\Eloquent\LegacyJsonDataDeclarations;
use Folklore\Eloquent\MediaReferences;
use Folklore\Eloquent\MediaUsagesSync;
use Folklore\Eloquent\SiteLocaleResolver;
use Folklore\Exceptions\ModuleRequirementMissing;
use Folklore\Http\Middleware\LocalMiddleware;
use Folklore\JsonData\Console\JsonReferencesRewriteCommand;
use Folklore\JsonData\Contracts\LocaleResolver;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataServiceProvider;
use Folklore\JsonData\JsonReference;
use Folklore\JsonData\Schema\Json;
use Folklore\JsonData\Schema\ReferenceType;
use Folklore\Mediatheque\Models\File as MediathequeFile;
use Folklore\Mediatheque\Models\Media as MediathequeMedia;
use Folklore\Mediatheque\Support\Models as MediathequeModels;
use Folklore\Models\Media;
use Folklore\Models\MediaFile;
use Folklore\Models\Page;
use Folklore\Pages\BlockRegistry;
use Folklore\Pages\BlocksType;
use Folklore\Pages\PagesModelsDiscovery;
use Folklore\Panneau\PanneauServiceProvider;
use Folklore\Repositories\Blocks;
use Folklore\Repositories\Medias;
use Folklore\Repositories\Organisations;
use Folklore\Repositories\Pages;
use Folklore\Repositories\Users;
use Folklore\Routing\UrlGeneratorMixin;
use Folklore\Services\CustomerIo\Client;
use Folklore\Services\CustomerIo\MailTransport;
use Folklore\Services\Google\Drive;
use Folklore\Services\Google\Maps;
use Folklore\Services\Google\Places;
use Folklore\Services\PubSubHubbub\PubSubHubbubManager;
use Folklore\Site\Manager as SiteManager;
use Folklore\Support\Concerns\RegistersBindings;
use Folklore\Support\Csv;
use Folklore\Support\OffsetPaginator;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Laravel\Fortify\Fortify;
use PubNub\PNConfiguration;
use PubNub\PubNub;
use Ramsey\Uuid\Uuid;

class ServiceProvider extends BaseServiceProvider
{
    use RegistersBindings;

    /**
     * The modules a site turns on in `config/site.php` (`site.modules`), with the
     * classes each one needs and the package that has them. A module that is off
     * registers and boots nothing (docs/decisions/0002).
     *
     * @var array<string, array<string, string>>
     */
    /**
     * The stubs of the `make:*` commands, which a site's `stubs/` overrides.
     */
    public const MAKE_STUBS = [
        'entity-contract.stub',
        'entity-model.stub',
        'repository-contract.stub',
        'repository-contract.full.stub',
        'repository.stub',
        'repository.full.stub',
    ];

    public const MODULES = [
        'medias' => [
            'Folklore\\Mediatheque\\Concerns\\HasMedias' => 'folklore/laravel-mediatheque ^2.0',
            // In laravel-image since 2.0.0-alpha.1
            'Folklore\\Image\\PendingImage' => 'folklore/laravel-image ^2.0',
        ],
        // Its locales are those of the LocaleResolver when laravel-locale isn't installed
        'pages' => [
            'Folklore\\Mediatheque\\Concerns\\HasMedias' => 'folklore/laravel-mediatheque ^2.0',
            'Cviebrock\\EloquentSluggable\\Sluggable' => 'cviebrock/eloquent-sluggable',
        ],
        'auth' => [
            'Laravel\\Fortify\\Fortify' => 'laravel/fortify',
        ],
        'panneau' => [
            // The newest interface of the adapter, in laravel-panneau since 5.0.0-alpha.27. composer.json
            // conflicts with the releases below 5.0.0-alpha.31, which moved some blocks on save.
            'Panneau\\Contracts\\Repositories\\PreloadsFields' => 'folklore/laravel-panneau ^5.0.0-alpha.31',
        ],
        'organisations' => [],
        'sites' => [],
        'http' => [],
        'assets' => [],
        'customerio' => [],
        'google' => [],
        'pubnub' => [
            'PubNub\\PubNub' => 'pubnub/pubnub',
        ],
        'pubsubhubbub' => [],
    ];

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/site.php', 'site');

        $this->checkModuleRequirements();

        $this->registerJsonData();

        $this->registerRepositories();

        if ($this->moduleEnabled('panneau')) {
            $this->app->register(PanneauServiceProvider::class);
        }

        if ($this->moduleEnabled('sites')) {
            $this->registerSite();
        }

        if ($this->moduleEnabled('customerio') && $this->app['config']->get('services.customerio') !== null) {
            $this->registerCustomerIo();
        }

        if ($this->moduleEnabled('pubsubhubbub') && $this->app['config']->get('pubsubhubbub') !== null) {
            $this->registerPubsubHubbub();
        }

        if ($this->moduleEnabled('google')) {
            $this->registerGoogle();
        }
    }

    /**
     * Whether a site turned a module on in `config/site.php`.
     */
    public function moduleEnabled(string $module): bool
    {
        return (bool) $this->app->make(Repository::class)->get('site.modules.'.$module, false);
    }

    /**
     * Fails early, with the package to require, when an enabled module needs one
     * that isn't installed.
     */
    protected function checkModuleRequirements(): void
    {
        foreach (self::MODULES as $module => $requirements) {
            if (! $this->moduleEnabled($module)) {
                continue;
            }
            foreach ($requirements as $class => $package) {
                if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
                    throw ModuleRequirementMissing::for($module, $package);
                }
            }
        }
    }

    /**
     * JSON data is laravel-json-data's (docs/decisions/0021). This package plugs into its
     * hooks what the package doesn't know: the 1.x declarations and macros, entities, the
     * mediatheque's usage graph, the pages models and the site's locales.
     */
    protected function registerJsonData(): void
    {
        $this->app->register(JsonDataServiceProvider::class);

        // The locales of translatable schema nodes: site.locales, then laravel-locale's
        $this->app->bind(LocaleResolver::class, SiteLocaleResolver::class);

        JsonData::declareUsing(Closure::fromCallable(new LegacyJsonDataDeclarations));

        // An entity stands for its model, or its id when the key's model isn't its model's
        JsonData::unwrapUsing(function (object $value, ?JsonReference $target): mixed {
            if ($value instanceof HasModel) {
                $model = $value->getModel();
                if (is_null($target) || $target->accepts($model)) {
                    return $model;
                }
            }
            if ($value instanceof ToEntity) {
                $value = $value->toEntity();
            }

            return $value instanceof Entity ? $value->id() : $value;
        });

        // The models that use laravel-mediatheque 2's HasMedias, in a module or not
        if (trait_exists('Folklore\\Mediatheque\\Concerns\\HasMedias')) {
            $mediaUsages = new MediaUsagesSync;
            JsonData::syncUsing(Closure::fromCallable($mediaUsages), Closure::fromCallable([$mediaUsages, 'synced']));
        }

        // Json::blocks(): a list of blocks of the site's types, in any model's schema, which
        // `onlyTypes()` and `exceptTypes()` restrict (docs/decisions/0026)
        Json::macro('blocks', fn (?int $depth = null): BlocksType => Container::getInstance()->make(BlockRegistry::class)->listSchema($depth));

        if ($this->moduleEnabled('pages')) {
            // The module's models, unless the site's models extend them (#133)
            JsonReferencesRewriteCommand::discoverUsing(fn () => (new PagesModelsDiscovery($this->app->basePath('app/Models')))());
        }
    }

    protected function registerRepositories()
    {
        if ($this->moduleEnabled('auth')) {
            $this->app->bind(
                Contracts\Repositories\Users::class,
                Users::class
            );
        }

        if ($this->moduleEnabled('medias')) {
            $this->app->bind(
                Contracts\Repositories\Medias::class,
                Medias::class
            );
        }

        // The block types of the site, for the pages and the other models (docs/decisions/0026)
        $this->app->singleton(BlockRegistry::class);

        if ($this->moduleEnabled('pages')) {
            $this->app->bind(
                Contracts\Repositories\Pages::class,
                Pages::class
            );

            $this->app->bind(
                Contracts\Repositories\Blocks::class,
                Blocks::class
            );
        }

        if ($this->moduleEnabled('organisations')) {
            $this->app->bind(
                Contracts\Repositories\Organisations::class,
                Organisations::class
            );
        }

        // The site's repositories, by contract: `app.repositories` (1.x), then
        // `site.repositories`, which `folklore:install` writes
        foreach (['app.repositories', 'site.repositories'] as $key) {
            $repositories = $this->app['config']->get($key, []);
            foreach (is_array($repositories) ? $repositories : [] as $contract => $implementation) {
                $this->app->bind($contract, $implementation);
            }
        }
    }

    /**
     * Sets the models of the medias module in `config('mediatheque.models')`, unless the
     * site sets its own there, maps the media reference keys, and adds `Json::media()` to
     * the nodes of JSON data schemas: `Json::media(transform: true)` keeps the edits of the
     * image for this use (the `transform` of an admin's media value), stored as
     * `{ "id": "media://…", "transform": {…} }` when there are some (docs/json-data.md).
     */
    protected function bootMediatheque(): void
    {
        $config = $this->app->make(Repository::class);
        foreach (['media' => [MediathequeMedia::class, Media::class], 'file' => [MediathequeFile::class, MediaFile::class]] as $key => [$default, $model]) {
            $current = $config->get('mediatheque.models.'.$key);
            if ($current === null || $current === $default) {
                $config->set('mediatheque.models.'.$key, $model);
            }
        }

        // `media://med_…` by uid, and `medias://12` by id (1.x). The first one is written:
        // `media` for new projects, `medias` for upgraded sites (site.medias.reference_key).
        // `site.medias.references.other_key` false maps only that one.
        $media = MediathequeModels::media();
        $keys = [
            'media' => JsonReference::to($media)->by('uid')->using(MediaReferences::class),
            'medias' => JsonReference::to($media)->using(MediaReferences::class),
        ];
        if ($config->get('site.medias.reference_key', 'media') === 'medias') {
            $keys = array_reverse($keys, true);
        }
        if ($config->get('site.medias.references.other_key', true) === false) {
            $keys = array_slice($keys, 0, 1, true);
        }
        JsonData::map($keys);

        // Json::media(): a reference of the key written, synced to the media of HasMedias.
        // Json::media(transform: true) keeps the edits of the image for this use beside it.
        $writeKey = array_key_first($keys);
        Json::macro('media', function (bool $transform = false) use ($writeKey): ReferenceType {
            $media = Json::reference($writeKey)->relation('medias');

            return $transform ? $media->properties(['transform' => Json::object()->additional()->nullable()]) : $media;
        });
    }

    /**
     * Pages refer to pages by the `page` key, mapped to the site's page model
     * (`site.pages.model`, docs/decisions/0023).
     */
    protected function bootPages(): void
    {
        JsonData::map(['page' => Page::pageModel()]);
    }

    protected function registerSite()
    {
        $this->app->singleton(Contracts\Site\Factory::class, function ($app) {
            return new SiteManager($app);
        });

        $this->app->alias(Contracts\Site\Factory::class, SiteManager::class);
    }

    /**
     * Register CustomerIo
     *
     * @return void
     */
    protected function registerCustomerIo()
    {
        $this->registerBindingsFromConfig(Client::class, [
            '$key' => 'services.customerio.key',
            '$siteId' => 'services.customerio.site_id',
            '$trackingKey' => 'services.customerio.tracking_key',
            '$apiBaseUrl' => 'services.customerio.api_base_url',
            '$trackBaseUrl' => 'services.customerio.track_base_url',
            '$debug' => ['services.customerio.debug', false],
        ]);

        $this->app->singleton('services.customerio', function () {
            return $this->app->make(Client::class);
        });

        $this->app->alias('services.customerio', CustomerIo::class);
    }

    protected function registerPubsubHubbub()
    {
        $this->app->singleton('services.pubsubhubbub.manager', function ($app) {
            return new PubSubHubbubManager($app);
        });

        $this->app->bind(
            Factory::class,
            'services.pubsubhubbub.manager'
        );
    }

    /**
     * Register Google
     *
     * @return void
     */
    protected function registerGoogle()
    {
        $this->registerBindingsFromConfig(Drive::class, []);

        $this->registerBindingsFromConfig(Maps::class, [
            '$key' => 'services.google.key',
        ]);

        $this->registerBindingsFromConfig(Places::class, [
            '$key' => 'services.google.key',
        ]);

        $this->app->alias(
            Drive::class,
            Contracts\Services\Google\Drive::class
        );

        $this->app->alias(
            Places::class,
            Contracts\Services\Google\Places::class
        );

        $this->app->alias(
            Maps::class,
            Contracts\Services\Google\Maps::class
        );
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        if ($this->moduleEnabled('medias')) {
            $this->bootMediatheque();
        }

        if ($this->moduleEnabled('pages')) {
            $this->bootPages();
        }

        if ($this->moduleEnabled('http')) {
            $this->bootHttp();
        }

        if ($this->moduleEnabled('auth')) {
            $this->bootAuth();
        }

        if ($this->moduleEnabled('pubnub')) {
            $this->bootPubNubBroadcaster();
        }

        if ($this->moduleEnabled('customerio')) {
            $this->bootMail();
        }

        // Console
        if ($this->app->runningInConsole()) {
            $this->commands([
                DaemonRestartCommand::class,
                InstallCommand::class,
                UpgradeCommand::class,
            ]);

            // The stubs of `folklore:install` and of the `make:*` commands, where they look
            // for the site's
            $this->publishes([
                __DIR__.'/../stubs/install' => $this->app->basePath('stubs/folklore/install'),
                ...array_combine(
                    array_map(fn (string $stub): string => __DIR__.'/../stubs/'.$stub, self::MAKE_STUBS),
                    array_map(fn (string $stub): string => $this->app->basePath('stubs/'.$stub), self::MAKE_STUBS),
                ),
            ], 'folklore-stubs');

            if ($this->moduleEnabled('assets')) {
                $this->commands([
                    AssetsViewCommand::class,
                ]);
            }

            if ($this->moduleEnabled('auth')) {
                $this->commands([
                    UsersCreateCommand::class,
                ]);
            }
        }

        if (
            $this->moduleEnabled('pubsubhubbub') &&
            $this->app['config']->get('pubsubhubbub') !== null &&
            $this->app->runningInConsole()
        ) {
            $this->commands([
                PubSubHubbubSubscribe::class,
                PubSubHubbubUnsubscribe::class,
            ]);
        }

        // Boot local environment
        if ($this->app->environment('local')) {
            $this->bootLocal();
        }
    }

    public function bootMail()
    {
        if ($this->app['config']->get('services.customerio') !== null) {
            Mail::extend('customerio', function (array $config = []) {
                return new MailTransport(
                    $this->app[CustomerIo::class],
                    $config
                );
            });
        }
    }

    public function bootHttp()
    {
        // Routing
        UrlGenerator::macro(
            'routeForReactRouter',
            $this->app->make(UrlGeneratorMixin::class)->routeForReactRouter()
        );

        // Paginator resolver
        OffsetPaginator::currentPageResolver(function ($paramName = 'offset') {
            $offset = $this->app['request']->input($paramName);

            if (filter_var($offset, FILTER_VALIDATE_INT) !== false && (int) $offset >= 0) {
                return (int) $offset;
            }

            return 0;
        });

        Response::macro('pixel', function ($status = 200) {
            return response(
                hex2bin(
                    '89504e470d0a1a0a0000000d494844520000000100000001010300000025db56ca00000003504c5445000000a77a3dda0000000174524e530040e6d8660000000a4944415408d76360000000020001e221bc330000000049454e44ae426082'
                ),
                $status
            )->header('Content-type', 'image/png');
        });

        // Values starting like a formula (=, +, -, @) are prefixed with a single
        // quote, so that a spreadsheet shows them as text instead of running
        // them, unless $escapeFormulas is false. Numbers are left as they are.
        Response::macro('csv', function (callable $getRows, $filename, bool $escapeFormulas = true) {
            try {
                $response = response()->streamDownload(
                    function () use ($getRows, $escapeFormulas) {
                        try {
                            $file = fopen('php://output', 'w+');

                            $page = 1;
                            $lastPage = 1;
                            $columns = null;

                            do {
                                $items = call_user_func($getRows, $page);

                                foreach ($items as $item) {
                                    if ($item instanceof JsonResource) {
                                        $row = json_decode(json_encode($item), true);
                                    } elseif ($item instanceof Arrayable) {
                                        $row = $item->toArray();
                                    } else {
                                        $row = $item;
                                    }
                                    if (is_null($columns)) {
                                        $columns = array_keys($row);
                                        $columns = collect($row)
                                            ->keys()
                                            ->toArray();
                                        fputcsv($file, $escapeFormulas ? Csv::escapeFormulas($columns) : $columns, escape: '\\');
                                    }
                                    fputcsv($file, $escapeFormulas ? Csv::escapeFormulas($row) : $row, escape: '\\');
                                }
                                $lastPage =
                                    $items instanceof AbstractPaginator ||
                                    ($items instanceof ResourceCollection &&
                                        $items->resource instanceof AbstractPaginator)
                                        ? $items->lastPage()
                                        : $lastPage;
                                unset($items);
                                $page += 1;
                            } while ($page <= $lastPage);
                            fclose($file);
                        } catch (Exception $e) {
                            Log::error($e);
                        }
                    },
                    $filename,
                    [
                        'Content-type' => 'text/csv; charset="utf-8"',
                        'Content-Disposition' => 'attachment; filename='.$filename,
                    ]
                );

                return $response;
            } catch (Exception $e) {
                Log::error($e);

                return response()->json(
                    ['error' => 'Failed to export CSV.'.$e->getMessage()],
                    500
                );
            }
        });
    }

    public function bootAuth()
    {
        // Auth
        $this->app['auth']->provider('repository', function ($app, $config) {
            return $this->app->make(
                $config['repository'] ?? Contracts\Repositories\Users::class
            );
        });

        Fortify::authenticateUsing(function (Request $request) {
            $provider = $this->app[StatefulGuard::class]->getProvider();
            $user = $provider->retrieveByCredentials([
                Fortify::username() => $request->{Fortify::username()},
            ]);

            if (
                $user &&
                $provider->validateCredentials($user, ['password' => $request->password])
            ) {
                // Fortify logs the user in without SessionGuard::attempt(), so
                // rehash here like attempt() does.
                if ($this->app['config']->get('hashing.rehash_on_login', true)) {
                    $provider->rehashPasswordIfRequired($user, ['password' => $request->password]);
                }

                return $user;
            }
        });

        // Fortify confirms passwords by reading the username as a property of
        // the user, which entities don't expose: check the password with the
        // user provider instead. A site can set its own callback in its
        // FortifyServiceProvider, which boots after this one.
        Fortify::confirmPasswordsUsing(function ($user, string $password) {
            return $this->app[StatefulGuard::class]
                ->getProvider()
                ->validateCredentials($user, ['password' => $password]);
        });
    }

    public function bootPubNubBroadcaster()
    {
        $this->app
            ->make(BroadcastManager::class)
            ->extend('pubnub', function ($app, $config) {
                $conf = new PNConfiguration;
                $conf->setUuid(Uuid::uuid4()->toString());
                $conf->setSubscribeKey(
                    data_get(
                        $config,
                        'subscribe_key',
                        $this->app['config']->get('services.pubnub.subscribe_key')
                    )
                );
                $conf->setPublishKey(
                    data_get(
                        $config,
                        'publish_key',
                        $this->app['config']->get('services.pubnub.publish_key')
                    )
                );
                $pubnub = new PubNub($conf);

                return new PubNubBroadcaster(
                    $pubnub,
                    data_get(
                        $config,
                        'namespace',
                        $this->app['config']->get('services.pubnub.namespace')
                    ),
                    $config
                );
            });
    }

    public function bootLocal()
    {
        // Publishes
        $this->publishes(
            [
                __DIR__.'/../migrations/' => database_path('migrations'),
            ],
            'migrations'
        );

        if ($this->moduleEnabled('assets')) {
            $this->app[Kernel::class]->pushMiddleware(
                LocalMiddleware::class
            );
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                EntityMakeCommand::class,
                RepositoryContractMakeCommand::class,
                RepositoryMakeCommand::class,
                EntityContractMakeCommand::class,
                EntityModelMakeCommand::class,
            ]);
        }
    }
}
