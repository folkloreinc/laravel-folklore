<?php

namespace Folklore\Tests\Feature\Auth;

use Folklore\Contracts\Entities\User as UserContract;
use Folklore\Contracts\Repositories\Entities;
use Folklore\Contracts\Repositories\QueryContextResolver;
use Folklore\Models\User as UserModel;
use Folklore\Tests\Feature\Auth\Fixtures\JoinedWorkspaceUsers;
use Folklore\Tests\Feature\Auth\Fixtures\WorkspaceUsers;
use Folklore\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * The `repository` auth provider resolves users within the repository's query context, as
 * its finds do (docs/decisions/0017).
 */
class UsersQueryContextTest extends TestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('auth.providers.users', [
            'driver' => 'repository',
            'repository' => WorkspaceUsers::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadLaravelMigrations(['--database' => 'testbench']);
        Schema::table('users', function (Blueprint $table) {
            $table->string('workspace')->nullable();
        });
    }

    private function user(string $email, string $workspace): UserModel
    {
        $user = new UserModel;
        $user->forceFill([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('secret'),
            'remember_token' => 'token-'.$email,
            'workspace' => $workspace,
        ])->save();

        return $user;
    }

    private function inWorkspace(string $workspace): void
    {
        $this->app->instance(QueryContextResolver::class, new class($workspace) implements QueryContextResolver
        {
            public function __construct(private string $workspace) {}

            public function resolve(Entities $repository): array
            {
                return ['workspace' => $this->workspace];
            }
        });
    }

    private function users(): WorkspaceUsers
    {
        return $this->app->make(WorkspaceUsers::class);
    }

    public function test_a_user_of_another_workspace_is_not_retrieved_by_id()
    {
        $ours = $this->user('ours@example.com', 'a');
        $theirs = $this->user('theirs@example.com', 'b');
        $this->inWorkspace('a');

        $this->assertNull($this->users()->retrieveById($theirs->id));
        $this->assertSame('ours@example.com', $this->email($this->users()->retrieveById($ours->id)));
    }

    public function test_a_user_of_another_workspace_is_not_retrieved_by_remember_token()
    {
        $ours = $this->user('ours@example.com', 'a');
        $theirs = $this->user('theirs@example.com', 'b');
        $this->inWorkspace('a');

        $this->assertNull($this->users()->retrieveByToken($theirs->id, 'token-theirs@example.com'));
        $this->assertSame(
            'ours@example.com',
            $this->email($this->users()->retrieveByToken($ours->id, 'token-ours@example.com')),
        );
        $this->assertNull($this->users()->retrieveByToken($ours->id, 'wrong-token'));
    }

    public function test_a_user_of_another_workspace_is_not_retrieved_by_credentials()
    {
        $this->user('ours@example.com', 'a');
        $this->user('theirs@example.com', 'b');
        $this->inWorkspace('a');

        $this->assertNull($this->users()->retrieveByCredentials([
            'email' => 'theirs@example.com',
            'password' => 'secret',
        ]));
        $this->assertSame('ours@example.com', $this->email($this->users()->retrieveByCredentials([
            'email' => 'ours@example.com',
            'password' => 'secret',
        ])));
    }

    public function test_a_user_of_another_workspace_is_not_found_by_email()
    {
        $this->user('theirs@example.com', 'b');
        $this->inWorkspace('a');

        $this->assertNull($this->users()->findByEmail('theirs@example.com'));
    }

    public function test_the_global_query_scopes_the_provider_too()
    {
        $theirs = $this->user('theirs@example.com', 'b');
        $scoped = $this->users()->withGlobalQuery(['workspace' => 'a']);

        $this->assertNull($scoped->retrieveById($theirs->id));
        $this->assertNull($scoped->retrieveByToken($theirs->id, 'token-theirs@example.com'));
        $this->assertNull($scoped->retrieveByCredentials(['email' => 'theirs@example.com']));
        $this->assertNotNull($this->users()->retrieveById($theirs->id));
    }

    public function test_a_guard_does_not_log_in_a_user_of_another_workspace()
    {
        $this->user('theirs@example.com', 'b');
        $this->inWorkspace('a');

        $this->assertFalse(Auth::attempt(['email' => 'theirs@example.com', 'password' => 'secret']));
    }

    public function test_without_a_context_users_are_retrieved_as_before()
    {
        $user = $this->user('john@example.com', 'a');
        $users = $this->users();

        $this->assertSame('john@example.com', $this->email($users->retrieveById($user->id)));
        $this->assertSame(
            'john@example.com',
            $this->email($users->retrieveByToken($user->id, 'token-john@example.com')),
        );
        $retrieved = $users->retrieveByCredentials(['email' => 'john@example.com', 'password' => 'secret']);
        $this->assertSame('john@example.com', $this->email($retrieved));
        $this->assertNotNull($retrieved);
        $this->assertTrue($users->validateCredentials($retrieved, ['password' => 'secret']));
        $this->assertNull($users->retrieveByCredentials(['password' => 'secret']));
        $this->assertTrue(Auth::attempt(['email' => 'john@example.com', 'password' => 'secret']));
    }

    public function test_a_context_resolver_that_reads_the_authenticated_user_gets_none_while_it_is_retrieved()
    {
        $ours = $this->user('ours@example.com', 'a');
        $this->app['session']->put(Auth::guard()->getName(), $ours->id);
        $resolver = new class implements QueryContextResolver
        {
            public int $depth = 0;

            /** @var list<string|null> */
            public array $seen = [];

            public function resolve(Entities $repository): array
            {
                if (++$this->depth > 2) {
                    throw new LogicException('The resolver is called again while it resolves.');
                }
                try {
                    $user = Auth::user();
                    $this->seen[] = $user instanceof UserContract ? $user->email() : null;

                    return ['workspace' => 'a'];
                } finally {
                    $this->depth--;
                }
            }
        };
        $this->app->instance(QueryContextResolver::class, $resolver);

        $this->assertSame('ours@example.com', $this->email(Auth::user()));
        $this->assertSame([null], $resolver->seen);
        $this->assertSame('ours@example.com', $this->email(Auth::user()));
    }

    public function test_the_provider_qualifies_its_columns_when_the_query_has_a_join()
    {
        Schema::create('workspaces', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('email')->nullable();
        });
        DB::table('workspaces')->insert(['name' => 'a', 'email' => 'team@example.com']);
        $user = $this->user('ours@example.com', 'a');
        $users = $this->app->make(JoinedWorkspaceUsers::class);

        $this->assertSame('ours@example.com', $this->email($users->retrieveById($user->id)));
        $this->assertSame('ours@example.com', $this->email($users->retrieveByToken($user->id, 'token-ours@example.com')));
        $this->assertSame('ours@example.com', $this->email($users->retrieveByCredentials(['email' => 'ours@example.com', 'password' => 'secret'])));
        $this->assertSame('ours@example.com', $this->email($users->retrieveByCredentials(['email' => ['ours@example.com']])));
    }

    private function email(mixed $user): ?string
    {
        return $user instanceof UserContract ? $user->email() : null;
    }
}
