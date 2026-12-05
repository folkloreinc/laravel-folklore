<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Contracts\Entities\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Panneau\Auth\Invitations;
use Panneau\Auth\Notifications\Invitation;
use Panneau\Auth\Notifications\VerifyEmail;

/**
 * The app of the admin on the users of the `repository` provider (#265): the reset, the account
 * page and the invitations save through the plugin's actions.
 */
class RepositoryUsersAppTest extends RepositoryUsersTestCase
{
    public function test_the_reset_of_the_app_sets_the_password_through_the_repository()
    {
        $user = $this->createUser('Ada', 'ada@example.com');
        DB::table('users')->where('email', 'ada@example.com')->update(['remember_token' => 'remembered']);
        $token = Password::broker()->createToken($user);

        // The rules of Panneau's default: Password::defaults(), at least 8 characters
        $this->postJson(self::API.'/auth/password/reset', ['token' => $token, 'email' => 'ada@example.com', 'password' => 'short'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->postJson(self::API.'/auth/password/reset', ['token' => $token, 'email' => 'ada@example.com', 'password' => 'a new password'])
            ->assertNoContent();

        $user = $this->findUser('ada@example.com');
        $this->assertTrue(Hash::check('a new password', (string) $user?->getAuthPassword()));
        // Renewed through the repository: remembered browsers are logged out
        $this->assertNotSame('remembered', $user?->getRememberToken());
        $this->assertGuest();
        $this->postJson(self::API.'/auth/login', ['email' => 'ada@example.com', 'password' => 'a new password'])->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_account_page_saves_through_the_repository()
    {
        $admin = $this->createUser('Admin', 'admin@example.com');
        $this->createUser('Grace', 'grace@example.com');
        $this->actingAs($admin);

        $this->getJson(self::API.'/account')->assertOk()
            ->assertJsonPath('data.name', 'Admin')
            ->assertJsonPath('data.email', 'admin@example.com');

        // The user as saved, read again from the repository
        $this->patchJson(self::API.'/account', ['name' => 'The Admin', 'email' => 'boss@example.com'])->assertOk()
            ->assertJsonPath('data.name', 'The Admin')
            ->assertJsonPath('data.email', 'boss@example.com');
        $saved = $this->findUser('boss@example.com');
        $this->assertSame('The Admin', $saved?->name());
        // Without the email verification, the new address stays verified
        $this->assertTrue($saved->hasVerifiedEmail());

        // Unique among the other users; the user's own address is theirs
        $this->patchJson(self::API.'/account', ['name' => 'The Admin', 'email' => 'grace@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        $this->patchJson(self::API.'/account', ['name' => 'Admin', 'email' => 'boss@example.com'])->assertOk();

        $this->putJson(self::API.'/account/password', ['currentPassword' => 'wrong', 'password' => 'a new password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currentPassword']);
        $this->putJson(self::API.'/account/password', ['currentPassword' => 'secret', 'password' => 'short'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
        $this->putJson(self::API.'/account/password', ['currentPassword' => 'secret', 'password' => 'a new password'])->assertNoContent();
        $this->assertTrue(Hash::check('a new password', (string) $this->findUser('boss@example.com')?->getAuthPassword()));
    }

    protected function withEmailVerification($app): void
    {
        $app['config']->set('panneau.auth.email_verification', true);
    }

    #[DefineEnvironment('withEmailVerification')]
    public function test_a_new_email_is_unverified_with_the_email_verification()
    {
        Notification::fake();
        $admin = $this->createUser('Admin', 'admin@example.com');
        $this->actingAs($admin);

        $this->patchJson(self::API.'/account', ['name' => 'Admin', 'email' => 'admin@example.com'])->assertOk();
        $this->assertTrue($this->findUser('admin@example.com')?->hasVerifiedEmail());

        $this->patchJson(self::API.'/account', ['name' => 'Admin', 'email' => 'boss@example.com'])->assertOk();
        $saved = $this->findUser('boss@example.com');
        $this->assertFalse($saved?->hasVerifiedEmail());
        // Panneau's link is sent when the user asks for it
        Notification::assertNothingSent();
        $this->actingAs($saved);
        $this->postJson(self::API.'/auth/email/verification')->assertNoContent();
        Notification::assertSentTo($saved, VerifyEmail::class);
    }

    public function test_an_invitation_is_accepted()
    {
        Notification::fake();
        $user = $this->app->make(Invitations::class)->invite('ada@example.com', 'Ada');
        $this->assertInstanceOf(User::class, $user);
        // The plugin's action created it verified: the invitation unmarked it
        $this->assertFalse($this->findUser('ada@example.com')?->hasVerifiedEmail());
        $url = null;
        Notification::assertSentTo($user, Invitation::class, function (Invitation $notification) use (&$url): bool {
            $url = $notification->url;

            return true;
        });
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $link);

        $this->postJson(self::API.'/auth/invitation', [...$link, 'password' => 'a new password'])->assertNoContent();

        $user = $this->findUser('ada@example.com');
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('Ada', $user->name());
        $this->assertTrue(Hash::check('a new password', $user->getAuthPassword()));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertAuthenticatedAs($user);

        // Once
        $this->postJson(self::API.'/auth/invitation', [...$link, 'password' => 'another password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        $this->assertTrue(Hash::check('a new password', (string) $this->findUser('ada@example.com')?->getAuthPassword()));
    }
}
