<?php

namespace App\Console\Commands;

use App\Core\System\SeedCredentials;
use App\Platform\Models\PlatformUser;
use App\Core\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * DEV security gate (doc 43) — deployment preflight, READ ONLY, run by deploy_release.sh BEFORE backup and migrations.
 * Refuses (exit 1) when : the target is not declared or does not match APP_ENV ; APP_ENV is local / testing on a
 * server ; APP_DEBUG is on ; the retired LEEZR_SEED_TEST_ADMINS flag is set ; LEEZR_PLATFORM_ADMIN_PASSWORD is public ;
 * the simulated antivirus is configured ; the database is not the expected one ; an account (Platform, or a seeded
 * demo account) still accepts a known public password (secure check : emails only, never a hash or a secret).
 */
class DeployPreflightCommand extends Command
{
    protected $signature = 'deploy:preflight {--target= : dev | prod} {--expect-database= : name of the database the release must use}';

    protected $description = 'Deployment preflight (read only) : environment identity, dangerous configuration, public passwords';

    /** demo accounts created by the historical DevSeeder / audit fixtures */
    private const SEEDED_EMAILS = ['owner@leezr.test', 'admin@leezr.test', 'bob@leezr.test', 'trial@leezr.test', 'pending@leezr.test', 'salarie@leezr.test', 'manager@leezr.test', 'consultation@leezr.test'];

    public function handle(): int
    {
        $target = (string) $this->option('target');
        $env = (string) app()->environment();
        $refusals = [];
        if (! in_array($target, ['dev', 'prod'], true)) {
            $refusals[] = 'target not declared (--target=dev|prod)';
        }
        if (in_array($env, ['local', 'testing'], true)) {
            $refusals[] = "APP_ENV={$env} on a deployed server (seeding and local shortcuts would apply)";
        }
        if ($target === 'prod' && $env !== 'production') {
            $refusals[] = "target prod but APP_ENV={$env}";
        }
        if ($target === 'dev' && $env === 'production') {
            $refusals[] = 'target dev but APP_ENV=production (wrong server or wrong .env)';
        }
        if (config('app.debug')) {
            $refusals[] = 'APP_DEBUG is on (stack traces exposed)';
        }
        if (env('LEEZR_SEED_TEST_ADMINS') !== null && env('LEEZR_SEED_TEST_ADMINS') !== false && env('LEEZR_SEED_TEST_ADMINS') !== '') {
            $refusals[] = 'LEEZR_SEED_TEST_ADMINS is set (retired : development accounts are provisioned explicitly)';
        }
        $configured = (string) env('LEEZR_PLATFORM_ADMIN_PASSWORD', '');
        if ($configured !== '' && SeedCredentials::isPublic($configured)) {
            $refusals[] = 'LEEZR_PLATFORM_ADMIN_PASSWORD is a public / short value';
        }
        if (config('documents.scanner.driver') === 'simulated') {
            $refusals[] = 'DOCUMENT_SCANNER=simulated (never on a server)';
        }
        $db = DB::connection()->getDatabaseName();
        $expected = (string) $this->option('expect-database');
        if ($expected !== '' && $db !== $expected) {
            $refusals[] = "database {$db} is not the expected {$expected}";
        }

        // accounts that still accept a known public value (bcrypt check, emails only)
        $exposed = [];
        $check = function ($rows, string $kind) use (&$exposed) {
            foreach ($rows as $r) {
                foreach (SeedCredentials::PUBLIC_VALUES as $v) {
                    if ($r->password && Hash::check($v, $r->password)) {
                        $exposed[] = "{$kind} ".preg_replace('/^(.).*(@.*)$/', '$1…$2', (string) $r->email); // deployment logs are public : masked
                        break;
                    }
                }
            }
        };
        $check(PlatformUser::query()->get(['email', 'password']), 'platform');
        $check(User::query()->whereIn('email', self::SEEDED_EMAILS)->orWhere('email', 'like', '%@leezr.test')->limit(200)->get(['email', 'password']), 'company');
        if ($exposed) {
            $refusals[] = count($exposed).' account(s) still accept a public password : '.implode(', ', $exposed).' (rotation required before deploying)';
        }

        $this->line("environment : APP_ENV={$env} · debug=".(config('app.debug') ? 'on' : 'off')." · database={$db} · driver=".config('database.connections.'.config('database.default').'.driver').' · scanner='.config('documents.scanner.driver', 'none'));
        foreach ($refusals as $r) {
            $this->error('REFUSED : '.$r);
        }
        $refusals ? $this->error('PREFLIGHT FAILED — nothing was migrated nor synchronised.') : $this->info('PREFLIGHT OK');

        return $refusals ? self::FAILURE : self::SUCCESS;
    }
}
