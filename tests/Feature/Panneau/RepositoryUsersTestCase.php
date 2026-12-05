<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Contracts\Entities\User;
use Folklore\Contracts\Repositories\Users;
use Folklore\Tests\TestCase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Panneau\Contracts\Auth\UserStore;
use Panneau\ServiceProvider as PanneauServiceProvider;
use Panneau\Support\Facade as Panneau;

/**
 * A site whose admin is in Panneau's `panneau` auth mode, on the default guard with the
 * `repository` user provider, and nothing of its own in `panneau.auth`: the panneau module sets
 * the plugin's `UserStore` and Fortify actions (#265).
 */
abstract class RepositoryUsersTestCase extends TestCase
{
    protected const API = '/panneau/api';

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), PanneauServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $config = $app['config'];
        $config->set('auth.providers.users', ['driver' => 'repository']);
        $config->set('hashing.bcrypt.rounds', 4);
        $config->set('panneau.locales', ['en']);
        $config->set('panneau.auth.mode', 'panneau');
        $config->set('panneau.auth.password_reset', true);
        $config->set('panneau.auth.invitations', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! interface_exists(UserStore::class)) {
            $this->markTestSkipped('Panneau before 5.0.0-alpha.40 has no UserStore.');
        }

        $this->loadLaravelMigrations(['--database' => 'testbench']);
        Gate::define('viewPanneau', fn ($user): bool => $user instanceof User && $user->email() !== 'refused@example.com');
        Panneau::routes();
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    protected function users(): Users
    {
        return $this->app->make(Users::class);
    }

    protected function createUser(string $name, string $email, string $password = 'secret', bool $verified = true): User
    {
        $user = $this->users()->create(['name' => $name, 'email' => $email, 'password' => Hash::make($password)]);
        if ($verified) {
            $user->markEmailAsVerified();
        }

        return $user;
    }

    protected function findUser(string $email): ?User
    {
        return $this->users()->findByEmail($email);
    }
}
