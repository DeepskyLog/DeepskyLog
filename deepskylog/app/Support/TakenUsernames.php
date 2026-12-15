<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A username that is still used in the data is not free, even without an
 * account: observations, sessions and messages belong to a username, so an
 * account registered with it would get them. These are the messages a deleted
 * account sent (`DeleteUser` keeps them) and the observations of the four
 * accounts the old site deleted without their observations (vvs00824, ...).
 * The columns compare without case, as `users.username` does.
 */
class TakenUsernames
{
    /** @var array<string, list<string>> */
    public const COLUMNS = [
        'observations' => ['observer_username'],
        'observation_sessions' => ['observerid'],
        'sessionObservers' => ['observer'],
        'messages' => ['sender', 'receiver'],
    ];

    public static function isTaken(string $username): bool
    {
        $username = trim($username);
        if ($username === '') {
            return false;
        }
        if (User::where('username', $username)->exists()) {
            return true;
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if (SchemaColumns::has($table, $column)
                    && DB::table($table)->where($column, $username)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The validation rule of a new username, with the message of `unique`.
     */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && self::isTaken($value)) {
                $fail('validation.unique')->translate();
            }
        };
    }
}
