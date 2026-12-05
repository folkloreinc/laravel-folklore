<?php

namespace Folklore\Panneau\Auth\Concerns;

use Closure;
use Folklore\Contracts\Repositories\Users;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\Rules\Password;

/**
 * The rules of the actions of the plugin, those of Panneau's defaults (after Fortify's stubs),
 * with the email unique among the users of the repository rather than in a table.
 *
 * @internal
 */
trait ValidatesUsers
{
    /**
     * @return array<string, list<mixed>>
     */
    protected function profileRules(Users $users, ?string $ignore = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', $this->uniqueEmail($users, $ignore)],
        ];
    }

    /**
     * @return list<mixed>
     */
    protected function passwordRules(): array
    {
        return ['required', 'string', Password::default(), 'confirmed'];
    }

    /**
     * No other user of the repository has the email (`findByEmail()`, in its query context).
     *
     * @param  string|null  $ignore  The id of the user whose email it is.
     */
    private function uniqueEmail(Users $users, ?string $ignore): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($users, $ignore): void {
            if (! is_string($value)) {
                return;
            }
            $other = $users->findByEmail($value);
            if ($other !== null && $other->id() !== $ignore) {
                $message = $fail('validation.unique');
                if ($message instanceof PotentiallyTranslatedString) {
                    $message->translate();
                }
            }
        };
    }
}
