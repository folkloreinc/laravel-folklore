<?php

namespace Folklore\Panneau\Auth;

use Illuminate\Contracts\Config\Repository as Config;
use Panneau\Auth\CreateNewUser as PanneauCreateNewUser;
use Panneau\Auth\EloquentUserStore;
use Panneau\Auth\ResetUserPassword as PanneauResetUserPassword;
use Panneau\Auth\UpdateUserPassword as PanneauUpdateUserPassword;
use Panneau\Auth\UpdateUserProfileInformation as PanneauUpdateUserProfileInformation;
use Panneau\Contracts\Auth\UserStore as UserStoreContract;

/**
 * Sets the `UserStore` and the Fortify actions of the plugin in `panneau.auth`, when the guard
 * of the admin (`panneau.auth.guard`, or the default guard) uses the `repository` driver: the
 * keys still at Panneau's defaults, or not set, get the plugin's class, and a site's own class
 * wins. With another driver, Panneau's defaults stay. Panneau releases before 5.0.0-alpha.40,
 * which have no `UserStore`, are left alone.
 *
 * @internal
 */
final class AuthDefaults
{
    /**
     * The plugin's class of each key of `panneau.auth`, and Panneau's default it replaces.
     *
     * @var array<string, array{class-string, class-string}>
     */
    public const KEYS = [
        'user_store' => [UserStore::class, EloquentUserStore::class],
        'create_user_using' => [CreateNewUser::class, PanneauCreateNewUser::class],
        'reset_password_using' => [ResetUserPassword::class, PanneauResetUserPassword::class],
        'update_profile_using' => [UpdateUserProfileInformation::class, PanneauUpdateUserProfileInformation::class],
        'update_password_using' => [UpdateUserPassword::class, PanneauUpdateUserPassword::class],
    ];

    public function __construct(private readonly Config $config) {}

    public function apply(): void
    {
        if (! interface_exists(UserStoreContract::class) || ! $this->guardUsesRepository()) {
            return;
        }

        foreach (self::KEYS as $key => [$class, $default]) {
            $value = $this->config->get('panneau.auth.'.$key);
            if ($value === null || $value === $default) {
                $this->config->set('panneau.auth.'.$key, $class);
            }
        }
    }

    private function guardUsesRepository(): bool
    {
        $guard = $this->config->get('panneau.auth.guard');
        if (! is_string($guard) || $guard === '') {
            $guard = $this->config->get('auth.defaults.guard');
        }
        $provider = is_string($guard) ? $this->config->get('auth.guards.'.$guard.'.provider') : null;

        return is_string($provider) && $this->config->get('auth.providers.'.$provider.'.driver') === 'repository';
    }
}
