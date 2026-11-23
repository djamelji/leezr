<?php

namespace App\Modules\Integrations\Api;

/**
 * ADR-871 — opaque public identifiers (`emp_…`, `abs_…`): never the auto-increment id. Base-36 of the id plus a
 * keyed checksum, so an identifier cannot be forged or enumerated, and decoding is checked against the type.
 */
final class PublicId
{
    public static function encode(string $prefix, int $id): string
    {
        $core = base_convert((string) ($id + 7919), 10, 36);

        return $prefix.'_'.$core.substr(hash_hmac('sha256', $prefix.$id, (string) config('app.key')), 0, 8);
    }

    public static function decode(string $prefix, ?string $public): ?int
    {
        if (! $public || ! preg_match('/^'.preg_quote($prefix, '/').'_([0-9a-z]+)([0-9a-f]{8})$/', $public, $m)) {
            return null;
        }
        $id = (int) base_convert($m[1], 36, 10) - 7919;

        return $id > 0 && hash_equals(substr(hash_hmac('sha256', $prefix.$id, (string) config('app.key')), 0, 8), $m[2]) ? $id : null;
    }
}
