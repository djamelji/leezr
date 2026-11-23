<?php

namespace App\Core\Automation;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * ADR-866 — per-action signing secret of a workflow "webhook" action.
 *
 * The secret is stored ENCRYPTED inside the action config (`secret_enc`, no migration), shown once in clear when it
 * is created or rotated, and only as a hint (`••••abcd`) afterwards. Client input can never set `secret_enc`.
 */
final class WorkflowWebhookSecrets
{
    public const PREFIX = 'whsec_';

    public static function generate(): string
    {
        return self::PREFIX.Str::random(40);
    }

    public static function encrypt(string $secret): string
    {
        return Crypt::encryptString($secret);
    }

    public static function decrypt(?string $encrypted): ?string
    {
        if (! $encrypted) {
            return null;
        }
        try {
            return Crypt::decryptString($encrypted);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Merge client actions with the stored ones: keep the stored secret of a webhook whose URL is unchanged, create a
     * new one for a new / changed URL or on `rotate_secret`. Returns [actions to store, clear secrets created].
     *
     * @return array{0: array, 1: array<int, string>}
     */
    public static function prepare(array $incoming, array $existing = []): array
    {
        $created = [];
        foreach ($incoming as $i => $action) {
            $config = is_array($action['config'] ?? null) ? $action['config'] : [];
            // never trust client-provided secret material
            unset($config['secret_enc'], $config['secret_hint'], $config['secret']);
            if (($action['type'] ?? null) === 'webhook') {
                $rotate = (bool) ($config['rotate_secret'] ?? false);
                unset($config['rotate_secret']);
                $previous = $existing[$i] ?? null;
                $keep = ! $rotate && ($previous['type'] ?? null) === 'webhook'
                    && ($previous['config']['url'] ?? null) === ($config['url'] ?? null)
                    && ! empty($previous['config']['secret_enc']);
                if ($keep) {
                    $config['secret_enc'] = $previous['config']['secret_enc'];
                } else {
                    $secret = self::generate();
                    $config['secret_enc'] = self::encrypt($secret);
                    $created[$i] = $secret;
                }
            }
            $incoming[$i] = ['type' => $action['type'] ?? null, 'config' => $config];
        }

        return [array_values($incoming), $created];
    }

    /** Public representation: never the encrypted blob, only a hint. */
    public static function mask(?array $actions): array
    {
        return array_map(function ($action) {
            if (! is_array($action)) {
                return $action;
            }
            $config = $action['config'] ?? [];
            if (is_array($config) && array_key_exists('secret_enc', $config)) {
                $clear = self::decrypt($config['secret_enc']);
                unset($config['secret_enc']);
                $config['secret_hint'] = $clear ? '••••'.substr($clear, -4) : null;
                $action['config'] = $config;
            }

            return $action;
        }, $actions ?? []);
    }

    /** Signature header value for a body: t={ts},v1={hmac}. */
    public static function sign(string $secret, string $body, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }
}
