<?php

namespace App;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Notifications\Notifiable;
use MongoDB\Laravel\Eloquent\Model as Eloquent;

/**
 * A plain laravel-mongodb model: users have no synced relationship.
 *
 * It no longer uses the AutoSync traits. In laravel-mongo-auto-sync 4.0 MainMongoTrait registers
 * an observer typed for MDModel, so any save() of a non-MDModel class using it throws a TypeError
 * (for example the remember-me token written at login).
 */
class User extends Eloquent implements AuthenticatableContract, AuthorizableContract
{
    use Authenticatable, Authorizable, Notifiable;

    /**
     * The fields any API response may expose.
     */
    public const PUBLIC_FIELDS = ['id', 'name', 'surname', 'email'];

    protected $connection = 'mongodb';

    protected $table = 'users';

    protected $hidden = ['password', 'remember_token', 'api_token'];

    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return ['id' => (string) $this->getKey()] + $this->only(array_slice(self::PUBLIC_FIELDS, 1));
    }
}
