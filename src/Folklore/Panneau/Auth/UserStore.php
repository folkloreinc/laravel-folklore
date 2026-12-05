<?php

namespace Folklore\Panneau\Auth;

use Folklore\Contracts\Entities\User;
use Folklore\Contracts\Repositories\Users;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Panneau\Auth\EloquentUserStore;
use Panneau\Contracts\Auth\UserStore as UserStoreContract;
use RuntimeException;

/**
 * The `panneau.auth.user_store` of the users of the `repository` provider (laravel-panneau
 * decision 0041): lists the users of the `Users` repository a page at a time, deletes them
 * through it, and reads the name and the email of its entities. The panneau module sets it
 * when the guard of the admin uses the `repository` driver.
 *
 * A provider that isn't a `Users` repository, such as the `eloquent` guard of another panel, is
 * left to Panneau's default, `EloquentUserStore`.
 */
final class UserStore implements UserStoreContract
{
    /**
     * Users read at a time by `all()`.
     */
    public const PAGE = 100;

    public function all(UserProvider $provider): iterable
    {
        if (! $provider instanceof Users) {
            yield from (new EloquentUserStore)->all($provider);

            return;
        }

        $page = 1;
        do {
            $users = $provider->get(['order' => ['id', 'asc']], $page, self::PAGE);
            foreach (is_iterable($users) ? $users : [] as $user) {
                if ($user instanceof Authenticatable) {
                    yield $user;
                }
            }
            $page++;
        } while ($users instanceof LengthAwarePaginator && $page <= $users->lastPage());
    }

    public function delete(UserProvider $provider, Authenticatable $user): void
    {
        if (! $provider instanceof Users) {
            (new EloquentUserStore)->delete($provider, $user);

            return;
        }

        $id = $user instanceof User ? $user->id() : $user->getAuthIdentifier();
        if (! is_scalar($id) || ! $provider->destroy((string) $id)) {
            throw new RuntimeException(sprintf('The user "%s" could not be deleted: the users repository did not find it.', is_scalar($id) ? (string) $id : ''));
        }
    }

    public function name(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->name() : (new EloquentUserStore)->name($user);
    }

    public function email(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->email() : (new EloquentUserStore)->email($user);
    }
}
