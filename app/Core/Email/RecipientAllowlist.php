<?php

namespace App\Core\Email;

use App\Platform\Models\PlatformSetting;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * ADR-936 — recipient guard of the NON-production environments (DEV is a real recipe environment : its e-mails are
 * really sent, but only to the addresses explicitly allowed by `mail.recipient_allowlist`). Applied to EVERY outgoing
 * message on the existing `MessageSending` hook (EmailEventSubscriber) : no second sending system.
 *
 *  - production : not applied ;
 *  - log / array transports, unit tests, local catch-all (Mailpit, APP_ENV=local) : not applied (nothing leaves) ;
 *  - any other case (a real SMTP outside production) : To / Cc / Bcc filtered ; empty list = nothing sent.
 * Logs never contain a recipient address, a subject or a body (counts and domains only).
 */
final class RecipientAllowlist
{
    private const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1', 'mailpit'];

    /** [transport, host] actually used — the platform SMTP settings first, exactly like EmailService::configureSmtp. */
    public static function effectiveTransport(): array
    {
        $platformHost = (PlatformSetting::first()?->email ?? [])['smtp_host'] ?? null;
        if (! empty($platformHost)) {
            return ['smtp', strtolower((string) $platformHost)];
        }
        $mailer = config('mail.mailers.'.config('mail.default'), []);

        return [(string) ($mailer['transport'] ?? config('mail.default')), strtolower((string) ($mailer['host'] ?? ''))];
    }

    public static function enforced(): bool
    {
        // the test runner keeps its fake transports unfiltered, unless a test asks for the real rule
        if (app()->isProduction() || (app()->runningUnitTests() && ! config('mail.recipient_allowlist_test_enforce', false))) {
            return false;
        }
        [$transport, $host] = self::effectiveTransport();
        if (in_array($transport, ['log', 'array'], true)) {
            return false;
        }

        return ! (app()->environment('local') && in_array($host, self::LOCAL_HOSTS, true));
    }

    /** @return list<string> lower-cased addresses and @domains */
    public static function entries(): array
    {
        return array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) config('mail.recipient_allowlist', '')))));
    }

    public static function configured(): bool
    {
        return self::entries() !== [];
    }

    public static function allows(string $email): bool
    {
        $email = strtolower(trim($email));
        $domain = '@'.substr(strrchr($email, '@') ?: '', 1);
        foreach (self::entries() as $e) {
            if ($e === $email || (str_starts_with($e, '@') && $e === $domain)) {
                return true;
            }
        }

        return false;
    }

    /** Filters the message in place. @return bool false = no allowed recipient left (do not send). */
    public static function filter(Email $message): bool
    {
        if (! self::enforced()) {
            return true;
        }
        $kept = 0;
        $dropped = [];
        foreach (['To', 'Cc', 'Bcc'] as $field) {
            $current = $message->{'get'.$field}();
            $allowed = array_values(array_filter($current, fn (Address $a) => self::allows($a->getAddress())));
            foreach (array_udiff($current, $allowed, fn ($a, $b) => strcmp($a->getAddress(), $b->getAddress())) as $a) {
                $dropped[] = substr(strrchr($a->getAddress(), '@') ?: '@?', 1);
            }
            $message->{strtolower($field)}(...$allowed);
            $kept += count($allowed);
        }
        if ($dropped !== []) {
            Log::info('mail.recipient_allowlist : recipients withheld outside production', ['withheld' => count($dropped), 'domains' => array_values(array_unique($dropped)), 'kept' => $kept]);
        }

        return $kept > 0;
    }
}
