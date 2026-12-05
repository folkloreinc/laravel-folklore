<?php

namespace Folklore\Repositories;

use Closure;
use Folklore\Contracts\Entities\HasModel;
use Folklore\Contracts\Entities\User as UserContract;
use Folklore\Contracts\Repositories\Users as UsersContract;
use Folklore\Models\User as UserModel;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;

class Users extends Entities implements UsersContract
{
    protected $userProvider;

    /**
     * Whether the provider is retrieving a user for the guard (`whileRetrievingAuthUser()`).
     */
    private bool $retrievingAuthUser = false;

    public function __construct(Hasher $hasher)
    {
        $this->userProvider = new EloquentUserProvider($hasher, get_class($this->newModel()));
    }

    protected function newModel(): Model
    {
        return new UserModel;
    }

    public function findById(string $id): ?UserContract
    {
        return parent::findById($id);
    }

    public function findByEmail(string $email): ?UserContract
    {
        $model = $this->whereLikeLiteral($this->newQueryInContext(), 'email', $email)->first();

        return to_entity($model);
    }

    public function create($data): UserContract
    {
        return parent::create($data);
    }

    public function update(string $id, $data): ?UserContract
    {
        return parent::update($id, $data);
    }

    protected function fillModel($model, $data)
    {
        // The role is not mass assignable on the model, so that it can't be
        // set from unvalidated input; the repository still accepts it. An empty role, as a
        // form sends an emptied field, is the role of a user without one: the column refuses null.
        if ($model instanceof UserModel && array_key_exists('role', $data)) {
            $role = $data['role'];
            $model->forceFill(['role' => $role === null || $role === '' ? UserModel::NO_ROLE : $role]);
            $data = Arr::except($data, ['role']);
        }

        // An empty password, like a form's blank field, keeps the current one. A password
        // that is already hashed with the app's hasher and options, by a form field or a
        // Fortify action, is kept as it is, as Laravel's `hashed` cast does; any other value,
        // a hash of another algorithm included, is hashed.
        $password = is_array($data) ? Arr::pull($data, 'password') : null;
        parent::fillModel($model, $data);

        if (is_int($password) || is_float($password)) {
            $password = (string) $password;
        }
        if (is_string($password) && $password !== '') {
            // As the `hashed` cast calls it: its docblock asks for an array, but it reads a hash
            /** @phpstan-ignore argument.type */
            $model->password = Hash::isHashed($password) && Hash::verifyConfiguration($password)
                ? $password
                : Hash::make($password);
        }
    }

    /**
     * Get the class name of the user model. Fortify finds the user of a
     * two-factor challenge with it, so the model must use Fortify's
     * TwoFactorAuthenticatable trait when two-factor authentication is enabled.
     *
     * @return class-string<Model>
     */
    public function getModel()
    {
        return get_class($this->newModel());
    }

    /**
     * Retrieve a user by their unique identifier, within the repository's query context, as
     * its finds (docs/decisions/0017).
     *
     * @param  mixed  $identifier
     * @return Authenticatable|null
     */
    public function retrieveById($identifier)
    {
        return to_entity($this->whileRetrievingAuthUser(fn () => $this->findModelByAuthIdentifier($identifier)));
    }

    /**
     * Retrieve a user by their unique identifier and "remember me" token, within the
     * repository's query context.
     *
     * @param  mixed  $identifier
     * @param  string  $token
     * @return Authenticatable|null
     */
    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        $model = $this->whileRetrievingAuthUser(fn () => $this->findModelByAuthIdentifier($identifier));
        $rememberToken = $model instanceof Authenticatable ? $model->getRememberToken() : null;
        if (! is_string($rememberToken) || $rememberToken === '') {
            return null;
        }

        return hash_equals($rememberToken, $token) ? to_entity($model) : null;
    }

    /**
     * The model whose auth identifier is `$identifier`, within the repository's query context.
     *
     * @param  mixed  $identifier
     *
     * @internal
     */
    protected function findModelByAuthIdentifier($identifier): ?Model
    {
        $model = $this->newModel();
        $name = $model instanceof Authenticatable ? $model->getAuthIdentifierName() : $model->getKeyName();
        $query = $this->newQueryInContext();

        return $query->where($query->qualifyColumn($name), $identifier)->first();
    }

    /**
     * Retrieves a user for the guard. A query context resolver may read the authenticated
     * user, `Auth::user()`, which calls the provider again while the guard retrieves the
     * user: that call finds no user, so the resolver gets none and gives its context
     * without one.
     *
     * @param  Closure(): ?Model  $retrieve
     *
     * @internal
     */
    protected function whileRetrievingAuthUser(Closure $retrieve): ?Model
    {
        if ($this->retrievingAuthUser) {
            return null;
        }

        $this->retrievingAuthUser = true;
        try {
            return $retrieve();
        } finally {
            $this->retrievingAuthUser = false;
        }
    }

    /**
     * Update the "remember me" token for the given user in storage.
     *
     * @param  string  $token
     * @return void
     */
    public function updateRememberToken(Authenticatable $user, $token)
    {
        if (! is_null($user)) {
            $id = $user instanceof UserContract ? $user->id() : $user->id;
            $model = $this->findModelById($id);

            return $this->userProvider->updateRememberToken($model, $token);
        }
    }

    /**
     * Retrieve a user by the given credentials, within the repository's query context. As
     * Laravel's Eloquent provider, every credential but the password is a condition: an array
     * one is a `whereIn`, a closure receives the query.
     *
     * @param  array<string, mixed>  $credentials
     * @return Authenticatable|null
     */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials)
    {
        $credentials = array_filter(
            $credentials,
            fn ($key) => ! str_contains((string) $key, 'password'),
            ARRAY_FILTER_USE_KEY
        );
        if (count($credentials) === 0) {
            return null;
        }

        return to_entity($this->whileRetrievingAuthUser(function () use ($credentials) {
            $query = $this->newQueryInContext();
            foreach ($credentials as $key => $value) {
                if (is_array($value) || $value instanceof Arrayable) {
                    $query->whereIn($query->qualifyColumn((string) $key), $value);
                } elseif ($value instanceof Closure) {
                    $value($query);
                } else {
                    $query->where($query->qualifyColumn((string) $key), $value);
                }
            }

            return $query->first();
        }));
    }

    /**
     * Validate a user against the given credentials.
     *
     * @return bool
     */
    public function validateCredentials(Authenticatable $user, array $credentials)
    {
        return $this->userProvider->validateCredentials($user, $credentials);
    }

    /**
     * Rehash the user's password if required, on the model behind the entity.
     *
     * @return void
     */
    public function rehashPasswordIfRequired(
        Authenticatable $user,
        #[\SensitiveParameter] array $credentials,
        bool $force = false
    ) {
        if ($user instanceof HasModel) {
            $user = $user->getModel();
        }

        $this->userProvider->rehashPasswordIfRequired($user, $credentials, $force);
    }
}
