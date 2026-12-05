<?php

namespace Folklore\Panneau\Auth;

use Folklore\Contracts\Repositories\Users;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Config\Repository as Config;
use Panneau\Panels\Panels;

/**
 * The `Users` repository of the admin: the user provider of the guard of the current panel
 * (`panneau.auth.guard`, or the default guard), when it is one, as the `repository` driver
 * gives it. The actions of the plugin save through it, so that a site's own repository
 * (`auth.providers.*.repository`) saves its users.
 *
 * @internal
 */
final class AdminUsersRepository
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly Config $config,
        private readonly Panels $panels,
    ) {}

    /**
     * The repository, or null when the guard's provider isn't a `Users` repository: the
     * actions then leave the users to Panneau's defaults.
     */
    public function current(): ?Users
    {
        $guard = $this->panels->config('auth.guard');
        $guard = is_string($guard) && $guard !== '' ? $guard : $this->auth->getDefaultDriver();
        $name = $this->config->get('auth.guards.'.$guard.'.provider');
        if (! is_string($name)) {
            return null;
        }
        $provider = $this->auth->createUserProvider($name);

        return $provider instanceof Users ? $provider : null;
    }
}
