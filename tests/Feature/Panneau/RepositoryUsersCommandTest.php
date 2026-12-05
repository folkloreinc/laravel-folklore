<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Contracts\Entities\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Panneau\Auth\Notifications\Invitation;
use Panneau\Auth\Notifications\ResetPassword;

/**
 * `php artisan panneau:user` on the users of the `repository` provider (#265): the plugin's
 * store lists and deletes them, and its actions create and save them.
 */
class RepositoryUsersCommandTest extends RepositoryUsersTestCase
{
    public function test_it_creates_lists_edits_and_deletes_users()
    {
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--generate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Created "ada@example.com"')
            ->assertSuccessful();
        $ada = $this->findUser('ada@example.com');
        $this->assertInstanceOf(User::class, $ada);
        $this->assertSame('Ada', $ada->name());
        // Whoever creates a user typed the address
        $this->assertTrue($ada->hasVerifiedEmail());
        $this->createUser('Grace', 'grace@example.com', verified: false);

        $this->artisan('panneau:user', ['action' => 'list'])
            ->expectsTable(['Id', 'Name', 'Email', 'Verified'], [
                [$ada->id(), 'Ada', 'ada@example.com', 'yes'],
                [$this->findUser('grace@example.com')?->id(), 'Grace', 'grace@example.com', 'no'],
            ])
            ->assertSuccessful();

        DB::table('users')->where('email', 'ada@example.com')->update(['remember_token' => 'remembered']);
        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--name' => 'Ada Lovelace', '--email' => 'lovelace@example.com', '--password' => true])
            ->expectsQuestion('Password', 'a new passphrase')
            // What the action saved, read again from the repository
            ->expectsOutputToContain('Saved "lovelace@example.com"')
            ->assertSuccessful();
        $user = $this->findUser('lovelace@example.com');
        $this->assertSame('Ada Lovelace', $user?->name());
        $this->assertTrue(Hash::check('a new passphrase', (string) $user?->getAuthPassword()));
        $this->assertNotSame('remembered', $user?->getRememberToken());
        $this->assertNotNull($user?->getRememberToken());

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => $ada->id(), '--generate' => true])
            ->expectsOutputToContain('The password is shown once')
            ->assertSuccessful();
        $this->assertFalse(Hash::check('a new passphrase', (string) $this->findUser('lovelace@example.com')?->getAuthPassword()));

        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'lovelace@example.com', '--force' => true])
            ->expectsOutputToContain('Deleted "lovelace@example.com"')
            ->assertSuccessful();
        $this->assertNull($this->findUser('lovelace@example.com'));
        $this->assertSame(1, $this->users()->count());
    }

    public function test_the_list_reads_the_users_a_page_at_a_time()
    {
        foreach (range(1, 102) as $index) {
            $this->createUser('User '.$index, 'user'.$index.'@example.com');
        }

        $this->assertSame(0, Artisan::call('panneau:user', ['action' => 'list']));

        $output = Artisan::output();
        $this->assertStringContainsString('user1@example.com', $output);
        $this->assertStringContainsString('user102@example.com', $output);
        $this->assertLessThan(strpos($output, 'user100@example.com'), strpos($output, 'user99@example.com'));
    }

    public function test_the_email_is_unique_among_the_users()
    {
        $this->createUser('Ada', 'ada@example.com');

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ADA@example.com', '--name' => 'Other', '--generate' => true, '--no-interaction' => true])
            ->assertFailed();
        $this->assertSame(1, $this->users()->count());
    }

    public function test_it_invites_and_sends_links()
    {
        Notification::fake();

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--invite' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Sent an invitation to "ada@example.com"')
            ->assertSuccessful();
        $ada = $this->findUser('ada@example.com');
        $this->assertInstanceOf(User::class, $ada);
        $this->assertFalse($ada->hasVerifiedEmail());
        Notification::assertSentTo($ada, Invitation::class);

        // A user that hasn't accepted gets a new invitation
        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a new invitation to "ada@example.com"')
            ->assertSuccessful();
        Notification::assertSentToTimes($ada, Invitation::class, 2);

        $grace = $this->createUser('Grace', 'grace@example.com');
        $this->assertSame(0, Artisan::call('panneau:user', ['action' => 'reset', 'user' => 'grace@example.com']));
        $this->assertSame(1, preg_match('~/panneau/auth/reset-password\?token=(\w+)&~', Artisan::output(), $match));
        $this->assertTrue(Password::broker()->tokenExists($grace, $match[1]));

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'grace@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a password reset link to "grace@example.com"')
            ->assertSuccessful();
        Notification::assertSentTo($grace, ResetPassword::class);
    }
}
