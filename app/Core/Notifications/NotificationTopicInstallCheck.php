<?php

namespace App\Core\Notifications;

/**
 * ADR-896 / ADR-897 — ONE check shared by `notifications:check-topics` (deployment prerequisite) and Platform ›
 * Notifications : every topic declared in code is installed (system:sync) with the same category / scope, and is
 * translated (fr, en). Retired topics (database only) are listed, never deleted. Read only.
 */
final class NotificationTopicInstallCheck
{
    /** @return array{ok: bool, declared: int, installed: int, missing: array, mismatch: array, untranslated: array, retired: array} */
    public static function run(): array
    {
        NotificationTopicRegistry::boot();
        $declared = NotificationTopicRegistry::all();
        $installed = NotificationTopic::query()->get()->keyBy('key');
        $missing = $mismatch = $untranslated = [];

        foreach ($declared as $key => $def) {
            $row = $installed->get($key);
            if (! $row) {
                $missing[] = $key;
            } elseif ($row->category !== $def['category'] || $row->scope !== $def['scope']) {
                $mismatch[] = ['key' => $key, 'database' => "{$row->category}/{$row->scope}", 'code' => "{$def['category']}/{$def['scope']}"];
            }
            $prefix = 'notifications.'.str_replace('.', '_', $key);
            foreach (['fr', 'en'] as $loc) {
                foreach (['title', 'body'] as $part) {
                    if (trans()->get("{$prefix}.{$part}", [], $loc, false) === "{$prefix}.{$part}") {
                        $untranslated[] = ['key' => $key, 'locale' => $loc, 'part' => $part];
                    }
                }
            }
        }

        return ['ok' => ! $missing && ! $mismatch, 'declared' => count($declared), 'installed' => $installed->count(), 'missing' => $missing,
            'mismatch' => $mismatch, 'untranslated' => $untranslated, 'retired' => $installed->keys()->diff(array_keys($declared))->values()->all()];
    }
}
