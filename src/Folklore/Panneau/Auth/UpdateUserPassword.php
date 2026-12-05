<?php

namespace Folklore\Panneau\Auth;

use Folklore\Contracts\Entities\User;
use Folklore\Panneau\Auth\Concerns\ValidatesUsers;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Validation\Factory as Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Panneau\Auth\UpdateUserPassword as PanneauUpdateUserPassword;

/**
 * The `panneau.auth.update_password_using` of the users of the `repository` provider, for the
 * account page: the current password, and a new one that follows `Password::defaults()`, saved
 * through the `Users` repository.
 *
 * A user that isn't an entity of a `Users` repository is left to Panneau's default.
 */
final class UpdateUserPassword implements UpdatesUserPasswords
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
    public function update($user, array $input): void
    {
        $users = $this->repository->current();
        if ($users === null || ! $user instanceof User) {
            $this->container->make(PanneauUpdateUserPassword::class)->update($user, $input);

            return;
        }

        /** @var array{current_password: string, password: string} $input */
        $input = $this->validator->make($input, [
            'current_password' => ['required', 'string'],
            'password' => $this->passwordRules(),
        ])->validate();
        if (! $this->hasher->check($input['current_password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => __('The provided password does not match your current password.')]);
        }

        $users->update($user->id(), ['password' => $this->hasher->make($input['password'])]);
    }
}
