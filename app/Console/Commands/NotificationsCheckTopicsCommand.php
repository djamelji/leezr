<?php

namespace App\Console\Commands;

use App\Core\Notifications\NotificationTopic;
use App\Core\Notifications\NotificationTopicRegistry;
use Illuminate\Console\Command;

/**
 * ADR-896 (Lot 5.1) — deployment prerequisite, READ-ONLY : every topic declared in code exists in the database (the
 * one `system:sync` installs), with the same category and scope, and has its French and English title + body. A topic
 * missing in the database makes its notifications silently fall back to e-mail only (or nothing) : the deployment
 * stops before activating the release. Topics only in the database (retired) are listed, never deleted.
 */
class NotificationsCheckTopicsCommand extends Command
{
    protected $signature = 'notifications:check-topics {--json : machine-readable report}';

    protected $description = 'Verify that every declared notification topic is installed (system:sync) and translated (fr, en)';

    public function handle(): int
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
                $mismatch[] = "{$key} (db {$row->category}/{$row->scope} ≠ code {$def['category']}/{$def['scope']})";
            }
            $prefix = 'notifications.'.str_replace('.', '_', $key);
            foreach (['fr', 'en'] as $loc) {
                foreach (['title', 'body'] as $part) {
                    if (trans()->get("{$prefix}.{$part}", [], $loc, false) === "{$prefix}.{$part}") {
                        $untranslated[] = "{$key} [{$loc}.{$part}]";
                    }
                }
            }
        }
        $retired = $installed->keys()->diff(array_keys($declared))->values()->all();
        $ok = ! $missing && ! $mismatch;

        if ($this->option('json')) {
            $this->line(json_encode(compact('ok', 'missing', 'mismatch', 'untranslated', 'retired') + ['declared' => count($declared)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->line(sprintf('Notification topics: %d declared, %d installed.', count($declared), $installed->count()));
            foreach ($missing as $k) { $this->error("MISSING in database (run system:sync): {$k}"); }
            foreach ($mismatch as $k) { $this->error("CATEGORY/SCOPE differs: {$k}"); }
            foreach ($untranslated as $k) { $this->warn("untranslated (label fallback): {$k}"); }
            foreach ($retired as $k) { $this->line("retired (database only, kept): {$k}"); }
            $ok ? $this->info('OK — every declared topic is installed.') : $this->error('FAILED — notifications would not be delivered for the topics above.');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
