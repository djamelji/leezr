<?php

namespace App\Console\Commands;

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
        $r = \App\Core\Notifications\NotificationTopicInstallCheck::run(); // ADR-897 : shared with Platform › Notifications

        if ($this->option('json')) {
            $this->line(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->line(sprintf('Notification topics: %d declared, %d installed.', $r['declared'], $r['installed']));
            foreach ($r['missing'] as $k) { $this->error("MISSING in database (run system:sync): {$k}"); }
            foreach ($r['mismatch'] as $m) { $this->error("CATEGORY/SCOPE differs: {$m['key']} (db {$m['database']} ≠ code {$m['code']})"); }
            foreach ($r['untranslated'] as $u) { $this->warn("untranslated (label fallback): {$u['key']} [{$u['locale']}.{$u['part']}]"); }
            foreach ($r['retired'] as $k) { $this->line("retired (database only, kept): {$k}"); }
            $r['ok'] ? $this->info('OK — every declared topic is installed.') : $this->error('FAILED — notifications would not be delivered for the topics above.');
        }

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
