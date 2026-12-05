<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Panneau\Auth\AuthDefaults;
use Folklore\Panneau\Auth\CreateNewUser;
use Folklore\Panneau\Auth\ResetUserPassword;
use Folklore\Panneau\Auth\UpdateUserPassword;
use Folklore\Panneau\Auth\UpdateUserProfileInformation;
use Folklore\Panneau\Auth\UserStore;
use Folklore\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\UserProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Panneau\Contracts\Auth\UserStore as UserStoreContract;
use Panneau\ServiceProvider as PanneauServiceProvider;

/**
 * The panneau module sets the plugin's `UserStore` and Fortify actions in `panneau.auth` when
 * the guard of the admin uses the `repository` driver, for the keys a site left to Panneau
 * (#265).
 */
class RepositoryUsersDefaultsTest extends TestCase
{
    private const OURS = [
        'user_store' => UserStore::class,
        'create_user_using' => CreateNewUser::class,
        'reset_password_using' => ResetUserPassword::class,
        'update_profile_using' => UpdateUserProfileInformation::class,
        'update_password_using' => UpdateUserPassword::class,
    ];

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), PanneauServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! interface_exists(UserStoreContract::class)) {
            $this->markTestSkipped('Panneau before 5.0.0-alpha.40 has no UserStore.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function keys(): array
    {
        return array_map(fn (string $key): mixed => config('panneau.auth.'.$key), array_combine(array_keys(self::OURS), array_keys(self::OURS)));
    }

    protected function repositoryProvider($app): void
    {
        $app['config']->set('auth.providers.users', ['driver' => 'repository']);
    }

    protected function siteActions($app): void
    {
        $this->repositoryProvider($app);
        $app['config']->set('panneau.auth.create_user_using', 'App\\Actions\\CreateNewUser');
    }

    protected function adminGuard($app): void
    {
        $app['config']->set('auth.providers.admins', ['driver' => 'repository']);
        $app['config']->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'admins']);
        $app['config']->set('panneau.auth.guard', 'admin');
    }

    #[DefineEnvironment('repositoryProvider')]
    public function test_the_guard_on_the_repository_driver_gets_the_plugins_classes()
    {
        $this->assertSame(self::OURS, $this->keys());
    }

    #[DefineEnvironment('adminGuard')]
    public function test_the_guard_of_the_admin_is_read()
    {
        $this->assertSame(self::OURS, $this->keys());
    }

    #[DefineEnvironment('siteActions')]
    public function test_a_sites_own_class_wins()
    {
        $this->assertEquals(['create_user_using' => 'App\\Actions\\CreateNewUser'] + self::OURS, $this->keys());
    }

    public function test_another_driver_keeps_panneaus_defaults()
    {
        $this->assertSame('eloquent', config('auth.providers.users.driver'));
        $this->assertSame(array_map(fn (array $classes): string => $classes[1], AuthDefaults::KEYS), $this->keys());
    }

    public function test_the_store_leaves_other_users_to_panneaus_default()
    {
        $store = new UserStore;
        $user = new GenericUser(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']);

        $this->assertSame('Ada', $store->name($user));
        $this->assertSame('ada@example.com', $store->email($user));
        $this->expectExceptionMessage('Listing the users needs an Eloquent user provider');
        iterator_to_array($store->all($this->createStub(UserProvider::class)));
    }
}
