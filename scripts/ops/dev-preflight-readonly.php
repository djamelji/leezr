<?php
/**
 * Security remediation gate (doc 44) — READ-ONLY preflight of a server, run with the release ALREADY INSTALLED there
 * (no push, no deployment, no GitHub Actions) :
 *
 *   php dev-preflight-readonly.php <path to the current release> [--expect-database=<db>] [--expect-env=<env>]
 *
 * Reports the EFFECTIVE configuration (config cache included, not only .env), the database identity, the Workforce 6.0
 * RC migrations already applied, every Platform / demo account that still accepts a known public password (emails
 * only — never a hash or a secret), backups, workers, scheduler and ClamAV. Writes nothing. Exit 1 on any refusal.
 */
$root = rtrim($argv[1] ?? '', '/');
if (! $root || ! is_file("$root/artisan")) { fwrite(STDERR, "usage: php dev-preflight-readonly.php <release path> [--expect-database=db] [--expect-env=env]\n"); exit(2); }
$opt = []; foreach (array_slice($argv, 2) as $a) { if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) { $opt[$m[1]] = $m[2]; } }
require "$root/vendor/autoload.php";
$app = require "$root/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$refusals = []; $out = fn ($k, $v) => print(str_pad($k, 28).": $v\n");
$env = app()->environment(); $debug = (bool) config('app.debug');
$out('release', $root);
$out('config cached', file_exists("$root/bootstrap/cache/config.php") ? 'yes (effective values below come from the cache)' : 'no');
$out('APP_ENV (effective)', $env); $out('APP_DEBUG (effective)', $debug ? 'on' : 'off');
$out('APP_URL host', parse_url((string) config('app.url'), PHP_URL_HOST) ?: '?');
$conn = config('database.default'); $driver = config("database.connections.$conn.driver");
$db = DB::connection()->getDatabaseName(); $version = DB::selectOne('select version() as v')->v;
$out('database', "$db · connection $conn · driver $driver · server $version");
$out('antivirus driver', (string) config('documents.scanner.driver', 'none'));
$out('realtime driver', (string) config('realtime.driver', env('REALTIME_DRIVER', '?')));
if (in_array($env, ['local', 'testing'], true)) { $refusals[] = "APP_ENV=$env on a server"; }
if ($debug) { $refusals[] = 'APP_DEBUG on'; }
if (! empty($opt['expect-env']) && $env !== $opt['expect-env']) { $refusals[] = "APP_ENV=$env, expected {$opt['expect-env']}"; }
if (! empty($opt['expect-database']) && $db !== $opt['expect-database']) { $refusals[] = "database $db, expected {$opt['expect-database']}"; }
$flag = env('LEEZR_SEED_TEST_ADMINS'); if ($flag !== null && $flag !== false && $flag !== '') { $refusals[] = 'LEEZR_SEED_TEST_ADMINS is set'; }
if (config('documents.scanner.driver') === 'simulated') { $refusals[] = 'simulated antivirus'; }

// accounts still accepting a known public value (bcrypt check ; emails only)
$public = ['password', 'secret', 'admin', 'changeme', 'demo', 'leezr', '123456', '12345678', 'password1', 'azerty'];
$exposed = [];
foreach ([['platform_users', null], ['users', "email like '%@leezr.test'"]] as [$table, $where]) {
    $q = DB::table($table)->select('email', 'password'); if ($where) { $q->whereRaw($where); }
    foreach ($q->limit(300)->get() as $r) { foreach ($public as $v) { if ($r->password && Hash::check($v, $r->password)) { $exposed[] = ($table === 'users' ? 'company ' : 'platform ').$r->email; break; } } }
}
$out('public-password accounts', $exposed ? count($exposed).' : '.implode(', ', $exposed) : 'none');
if ($exposed) { $refusals[] = count($exposed).' account(s) accept a public password'; }

// Workforce 6.0 RC migrations already applied
$rc = ['2026_12_21_000001_create_workforce_contract_amendments_table', '2026_12_21_000002_add_current_contract_uniqueness', '2026_12_22_000001_create_live_core_tables', '2026_12_23_000001_create_workforce_shift_swaps_table', '2026_12_24_000001_create_time_tracking_policies', '2026_12_25_000001_create_public_api_and_integrations', '2026_12_26_000001_create_ai_assistant_tables', '2026_12_27_000001_create_workforce_extensions_tables', '2026_12_28_000001_create_market_rule_proposals_table', '2026_12_29_000001_add_receipt_to_workforce_expenses', '2026_12_30_000001_widen_integration_sync_runs_status'];
$ran = DB::table('migrations')->whereIn('migration', $rc)->pluck('migration')->all();
$out('migrations recorded', DB::table('migrations')->count().' · RC already applied: '.count($ran).' / '.count($rc));

// operations (read only)
$shared = dirname(dirname($root)).'/shared';
$backups = glob("$shared/backups/*.sql.gz") ?: [];
usort($backups, fn ($a, $b) => filemtime($b) <=> filemtime($a));
$out('backups (latest 3)', $backups ? implode(' | ', array_map(fn ($f) => basename($f).' '.round(filesize($f) / 1048576, 1).'MB '.date('Y-m-d H:i', filemtime($f)), array_slice($backups, 0, 3))) : 'none found in '.$shared.'/backups');
$out('queue workers', trim((string) shell_exec("pgrep -fa 'artisan queue:work' 2>/dev/null | grep -c . ")).' process(es)');
$out('scheduler (crontab)', trim((string) shell_exec("crontab -l 2>/dev/null | grep -c 'schedule:run'")).' line(s)');
$clam = trim((string) shell_exec('command -v clamdscan clamd 2>/dev/null'));
$sock = (string) config('documents.scanner.clamav_socket', '');
$out('ClamAV', ($clam ?: 'not installed').' · socket '.($sock && file_exists(preg_replace('#^unix://#', '', $sock)) ? 'present' : 'absent'));

foreach ($refusals as $r) { echo "REFUSED : $r\n"; }
echo $refusals ? "PREFLIGHT FAILED (read only — nothing changed)\n" : "PREFLIGHT OK (read only — nothing changed)\n";
exit($refusals ? 1 : 0);
