<?php

namespace Folklore\Panneau\Auth;

use Folklore\Contracts\Entities\User;
use Folklore\Panneau\Auth\Concerns\ValidatesUsers;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as Validator;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Panneau\Auth\UpdateUserProfileInformation as PanneauUpdateUserProfileInformation;
use Panneau\Panels\Panels;

/**
 * The `panneau.auth.update_profile_using` of the users of the `repository` provider, for the
 * account page and `panneau:user edit --name --email`: a name, and an email that no other user
 * has, saved through the `Users` repository.
 *
 * With the email verification of the `panneau` mode (`panneau.auth.email_verification`), a new
 * email is unmarked as verified. Unlike Panneau's default, no link is sent with it: the app
 * asks the user to verify their address, and sends Panneau's link when they ask for it.
 *
 * A user that isn't an entity of a `Users` repository is left to Panneau's default.
 */
final class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    use ValidatesUsers;

    public function __construct(
        private readonly AdminUsersRepository $repository,
        private readonly Validator $validator,
        private readonly Panels $panels,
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
            $this->container->make(PanneauUpdateUserProfileInformation::class)->update($user, $input);

            return;
        }

        /** @var array{name: string, email: string} $input */
        $input = $this->validator->make($input, $this->profileRules($users, $user->id()))->validate();

        $changed = $input['email'] !== $user->email();
        $saved = $users->update($user->id(), ['name' => $input['name'], 'email' => $input['email']]);
        if ($changed && $saved !== null && $this->verifiesEmail()) {
            $saved->markEmailAsUnverified();
        }
    }

    /**
     * Whether the `panneau` mode verifies the addresses, as Panneau's `EmailVerification` says.
     */
    private function verifiesEmail(): bool
    {
        return $this->panels->config('auth.mode') === 'panneau'
            && $this->panels->config('auth.email_verification') === true;
    }
}
