<?php

namespace App\Core\System;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * DEV security gate (doc 43) — credentials of SEEDED accounts. One rule, whatever APP_ENV :
 *   a synchronisation / seeding NEVER replaces the credentials of an existing account (no password, no
 *   password_set_at, no 2FA, no role granted to an existing account) ;
 *   a NEW seeded account never receives a known public password : the value comes from LEEZR_SEED_PASSWORD_FILE
 *   (isolated environments only, refused when public or short) or is a strong random one (reset by « forgot password »).
 * No secret is hard-coded.
 */
final class SeedCredentials
{
    /** marker used in seed attribute arrays : « give a password only if the account is created » */
    public const NEW = "\0seed-new-password\0";

    /** values that must never be seeded (public, guessable) — compared case-insensitively */
    public const PUBLIC_VALUES = ['password', 'secret', 'admin', 'changeme', 'demo', 'leezr', '123456', '12345678', 'password1', 'azerty'];

    /** isolated = the testing environment, or local on a loopback / socket database (never a shared server) */
    public static function isolated(): bool
    {
        if (app()->environment('testing')) {
            return true;
        }
        if (! app()->environment('local')) {
            return false;
        }
        $cfg = config('database.connections.'.config('database.default'), []);
        if (($cfg['driver'] ?? null) === 'sqlite') {
            return true;
        }

        return ! empty($cfg['unix_socket']) || in_array((string) ($cfg['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true);
    }

    public static function isPublic(?string $password): bool
    {
        return $password === null || mb_strlen($password) < 12 || in_array(mb_strtolower($password), self::PUBLIC_VALUES, true);
    }

    /** password for a NEW seeded account */
    public static function forNewAccount(): string
    {
        $file = (string) env('LEEZR_SEED_PASSWORD_FILE', '');
        if ($file !== '' && self::isolated() && is_readable($file)) {
            $value = trim((string) file_get_contents($file));
            if (! self::isPublic($value)) {
                return $value;
            }
        }

        return Str::password(32);
    }

    /**
     * updateOrCreate that never touches the credentials of an existing account : on an existing row, `password`,
     * `password_set_at` and 2FA columns are dropped from the update ; on creation, SeedCredentials::NEW (or any public
     * value) becomes forNewAccount().
     *
     * @param  class-string<Model>  $model
     */
    public static function upsert(string $model, array $match, array $attributes): Model
    {
        return DB::transaction(function () use ($model, $match, $attributes) {
            $existing = $model::query()->where($match)->lockForUpdate()->first();
            if ($existing) {
                $safe = array_diff_key($attributes, array_flip(['password', 'password_set_at', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'remember_token']));
                $existing->fill($safe);
                $existing->isDirty() && $existing->save();

                return $existing;
            }
            if (array_key_exists('password', $attributes) && ($attributes['password'] === self::NEW || self::isPublic((string) $attributes['password']))) {
                $attributes['password'] = self::forNewAccount();
            }

            return $model::query()->create($match + $attributes);
        });
    }
}
