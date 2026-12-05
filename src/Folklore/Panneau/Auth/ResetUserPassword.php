<?php

namespace Folklore\Panneau\Auth;

use Folklore\Contracts\Entities\User;
use Folklore\Panneau\Auth\Concerns\ValidatesUsers;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Validation\Factory as Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Panneau\Auth\ResetUserPassword as PanneauResetUserPassword;

/**
 * The `panneau.auth.reset_password_using` of the users of the `repository` provider: a new
 * password that follows `Password::defaults()`, without the current one, saved through the
 * `Users` repository. The reset of the app, `panneau:user edit --password` and accepting an
 * invitation set passwords with it.
 *
 * A user that isn't an entity of a `Users` repository is left to Panneau's default.
 */
final class ResetUserPassword implements ResetsUserPasswords
{
    use ValidatesUsers;

    public function __construct(
        private readonly AdminUsersRepository $repository,
        private readonly Validator $validator,
        private readonly Hasher $hasher,
        private readonly Container $container,
    ) {}

    /**
     * @param  mixed  $user
     * @param  array<string, mixed>  $input
     */
    public function reset($user, array $input): void
    {
        $users = $this->repository->current();
        if ($users === null || ! $user instanceof User) {
            $this->container->make(PanneauResetUserPassword::class)->reset($user, $input);

            return;
        }

        /** @var array{password: string} $input */
        $input = $this->validator->make($input, ['password' => $this->passwordRules()])->validate();

        $users->update($user->id(), ['password' => $this->hasher->make($input['password'])]);
    }
}
