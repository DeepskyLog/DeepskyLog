<?php

namespace App\Support;

use Illuminate\Support\Facades\Hash;

/**
 * Passwords of the old DeepskyLog: md5(htmlentities($password)), 32 hex digits.
 *
 * users:rehash-md5-passwords wraps the remaining ones in bcrypt (bcrypt of the
 * MD5 hash), so no plain MD5 hash stays in the database; check() accepts both
 * forms. The login replaces either with a normal hash of the password.
 *
 * Nothing tells a wrapped hash from the bcrypt hash of a normal password, and
 * a wrapped hash is the bcrypt of 32 hex digits: checked as a normal hash, it
 * would take the MD5 hash itself, from a copy of the old database, as the
 * password. So a typed password of 32 hex digits is never checked as a normal
 * password (isRefusedPassword()), only through check() against its own MD5,
 * and nobody can choose such a password. The old site (lib/observers.php,
 * checkPassword()) follows the same rule.
 */
class LegacyPassword
{
    public static function isMd5(?string $hash): bool
    {
        return $hash !== null && preg_match('/^[0-9a-f]{32}$/i', $hash) === 1;
    }

    /**
     * Whether a password typed or chosen is 32 hex digits, the form of an MD5
     * hash: such a password is never checked against a bcrypt hash as is, and
     * passwordRules() refuses it.
     */
    public static function isRefusedPassword(?string $password): bool
    {
        return self::isMd5($password);
    }

    public static function md5(string $password): string
    {
        return md5(htmlentities($password));
    }

    /**
     * Whether $password matches a stored MD5 hash, plain or wrapped in bcrypt.
     */
    public static function check(?string $password, ?string $hash): bool
    {
        if ($password === null || $password === '' || $hash === null || $hash === '') {
            return false;
        }

        if (self::isMd5($hash)) {
            return hash_equals(strtolower($hash), self::md5($password));
        }

        return self::isWrapped($hash) && Hash::check(self::md5($password), $hash);
    }

    /**
     * Whether $password is the account's password, as the login checks it: a
     * bcrypt hash (a password of 32 hex digits never, see isRefusedPassword()),
     * or the MD5 password of the old DeepskyLog, plain or wrapped.
     */
    public static function verify(?string $password, ?string $hash): bool
    {
        if ($password === null || $password === '' || $hash === null || $hash === '') {
            return false;
        }

        if (! self::isMd5($hash) && ! self::isRefusedPassword($password) && Hash::check($password, $hash)) {
            return true;
        }

        return self::check($password, $hash);
    }

    public static function wrap(string $md5): string
    {
        return Hash::make(strtolower($md5));
    }

    private static function isWrapped(string $hash): bool
    {
        return (password_get_info($hash)['algoName'] ?? null) === 'bcrypt';
    }
}
