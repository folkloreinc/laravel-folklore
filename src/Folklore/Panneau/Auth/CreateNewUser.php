<?php

namespace Folklore\Panneau\Auth;

use Folklore\Panneau\Auth\Concerns\ValidatesUsers;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Validation\Factory as Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Panneau\Auth\CreateNewUser as PanneauCreateNewUser;

/**
 * The `panneau.auth.create_user_using` of the users of the `repository` provider: a name, an
 * email that no other user has, and a password that follows `Password::defaults()`, as
 * Panneau's default, created through the `Users` repository. The address is marked verified,
 * as Panneau's default does: whoever creates a user typed it, and an invitation unmarks it.
 *
 * When the guard of the admin isn't on a `Users` repository, Panneau's default creates the user.
 */
final class CreateNewUser implements CreatesNewUsers
{
    use ValidatesUsers;

    public function __construct(
        private readonly AdminUsersRepository $repository,
        private readonly Validator $validator,
        private readonly Hasher $hasher,
        private readonly Container $container,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): Authenticatable
    {
        $users = $this->repository->current();
        if ($users === null) {
            $default = $this->container->make(PanneauCreateNewUser::class);

            return $default->create($input);
        }

        /** @var array{name: string, email: string, password: string} $input */
        $input = $this->validator->make($input, [
            ...$this->profileRules($users),
            'password' => $this->passwordRules(),
        ])->validate();

        // Hashed here: the repository keeps a hash of the app's hasher as it is
        $user = $users->create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $this->hasher->make($input['password']),
        ]);
        $user->markEmailAsVerified();

        return $user;
    }
}
