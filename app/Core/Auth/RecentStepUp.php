<?php

namespace App\Core\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;

/**
 * Mission 2 (owner, 2026-12-13) — a RECENT strong authentication, reusable for a short window by explicitly allowed
 * operations. Never the TOTP code itself : a server-side proof kept in the server session, bound to
 *  - the guard and the user who verified the factor,
 *  - the session id at verification time (a new session — login, regenerate — has no proof),
 *  - a FINGERPRINT of the verified second-factor credential (id, secret, confirmation) and of the password : disabling,
 *    re-enrolling or resetting the factor, or changing the password, voids the proof,
 * with a STRICT absolute expiry (no sliding). It proves « this operator passed a fresh factor in this session a moment
 * ago », nothing more : every operation still checks the operator's CURRENT permissions, and an operation that is not
 * explicitly allowed to accept it (pairing, transfer, revocation…) keeps asking for a fresh factor.
 * The session is shared by the `web` and `platform` scopes (ADR-801.1) : the proof names its guard, and ScopedLogout
 * forgets it. Only a hash is stored ; never a code, never a secret, never logged.
 *
 * ADR-974.8 (P1c-5.9) — the proof names its FACTOR. `totp` (above) is the only one a caller accepts by default. A
 * `password` proof exists for an account WITHOUT an active second factor (company accounts : 2FA is optional there) :
 * recorded only right after a successful password check, fingerprinted on the password hash alone, and void as soon as
 * a second factor becomes active or the password changes. Only a caller that explicitly accepts it consults it (the
 * data-export download) ; a `totp` proof satisfies any caller. A proof recorded before the factor existed is a `totp` one.
 */
final class RecentStepUp
{
    private const KEY = 'auth.recent_step_up';

    public const TOTP = 'totp';

    public const PASSWORD = 'password';

    public static function window(): int
    {
        return max(0, (int) config('auth.step_up.window', 900));
    }

    /** Called right after a successful fresh-factor verification of $user in this session. */
    public static function record(Session $session, Authenticatable $user, string $guard): void
    {
        self::put($session, $user, $guard, self::TOTP);
    }

    /**
     * ADR-974.8 — called right after a successful check of $user's password (never on a « remember me », never from a
     * session), ONLY for an account without an active second factor : with one, its fresh code is required.
     */
    public static function recordPassword(Session $session, Authenticatable $user, string $guard): void
    {
        if (self::credential($user) !== null) {
            throw new \LogicException('An account with an active second factor proves itself with a fresh code, not its password.');
        }
        self::put($session, $user, $guard, self::PASSWORD);
    }

    private static function put(Session $session, Authenticatable $user, string $guard, string $factor): void
    {
        $fingerprint = self::fingerprint($user, $factor);
        if ($fingerprint === null) {
            return;
        }
        $session->put(self::KEY, ['guard' => $guard, 'user' => (string) $user->getAuthIdentifier(), 'factor' => $factor, 'fingerprint' => $fingerprint,
            'session' => $session->getId(), 'at' => now()->getTimestamp()]);
    }

    /** The end of the window when $user holds a valid recent proof in this session, null otherwise. */
    public static function validUntil(Session $session, Authenticatable $user, string $guard, array $accepted = [self::TOTP]): ?\DateTimeImmutable
    {
        $proof = $session->get(self::KEY);
        if (! is_array($proof) || ($proof['guard'] ?? null) !== $guard || ($proof['user'] ?? null) !== (string) $user->getAuthIdentifier()
            || ($proof['session'] ?? null) !== $session->getId()) {
            return null;
        }
        $factor = $proof['factor'] ?? self::TOTP; // a proof recorded before ADR-974.8 is a second-factor one
        if (! in_array($factor, [self::TOTP, self::PASSWORD], true) || ! in_array($factor, [...$accepted, self::TOTP], true)) {
            return null; // a totp proof satisfies any caller ; a password one, only a caller that accepts it
        }
        $at = (int) ($proof['at'] ?? 0);
        $now = now()->getTimestamp();
        if ($at > $now || $now - $at >= self::window()) {
            return null;
        }
        $fingerprint = self::fingerprint($user, $factor);
        if ($fingerprint === null || ! hash_equals($fingerprint, (string) ($proof['fingerprint'] ?? ''))) { // factor or password changed since
            return null;
        }

        return (new \DateTimeImmutable)->setTimestamp($at + self::window());
    }

    public static function holds(Session $session, Authenticatable $user, string $guard, array $accepted = [self::TOTP]): bool
    {
        return self::validUntil($session, $user, $guard, $accepted) !== null;
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::KEY);
    }

    private static function credential(Authenticatable $user): ?TwoFactorCredential
    {
        return TwoFactorCredential::query()->where('authenticatable_type', get_class($user))
            ->where('authenticatable_id', $user->getAuthIdentifier())->where('enabled', true)->whereNotNull('confirmed_at')->first();
    }

    /**
     * totp : HMAC of the ENABLED, confirmed credential and of the password hash ; null without an active second factor.
     * password : HMAC of the password hash alone ; null as soon as a second factor is active (its code is then required).
     */
    private static function fingerprint(Authenticatable $user, string $factor): ?string
    {
        $c = self::credential($user);
        if ($factor === self::PASSWORD) {
            return $c === null ? hash_hmac('sha256', 'password|'.$user->getAuthPassword(), (string) config('app.key')) : null;
        }
        if ($c === null) {
            return null;
        }

        return hash_hmac('sha256', implode('|', [$c->id, (string) $c->getRawOriginal('secret'), (string) $c->getRawOriginal('confirmed_at'),
            (string) $user->getAuthPassword()]), (string) config('app.key'));
    }
}
