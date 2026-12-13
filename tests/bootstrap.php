<?php

/*
 * ADR-966.29 (P1c-3 ter) — every PHPUnit process runs in its own world.
 *
 * Two suites run side by side in one worktree (a SQLite suite and a MySQL suite, two sessions, a CI matrix) used to share
 * storage/ : Storage::fake() of one wiped the files the other had just written (M7Lot4 « previous bytes », ZipArchive
 * « failure to create temporary file »). Isolation is structural, not a convention : each process gets
 *  - its own storage tree (storage/framework/testing/runs/<run>) : disks, Storage::fake, archives, views, cache files ;
 *  - its own Redis key prefix (leezr-test-<run>-) ;
 * and removes only that tree at exit. The run id is TEST_RUN_ID when given (CI), else the pid and a random suffix ; it is not
 * exported, so a PHPUnit started by a test gets its own world and never deletes this one.
 * Shared and read-only : the dompdf fonts. Shared on purpose : storage/logs (testing.log, append-only).
 * The database is chosen by the caller (in-memory SQLite by default ; scripts/test-mysql.sh creates an ephemeral one).
 */

$loader = require __DIR__.'/../vendor/autoload.php';

// ADR-974.3 — the run proves THIS checkout's code or stops : loaded by path, never through the autoloader under suspicion
require_once __DIR__.'/Support/CheckoutIsolation.php';
Tests\Support\CheckoutIsolation::enforce(dirname(__DIR__), $loader);

// No test ever reaches Stripe : the SDK's HTTP client refuses (like Http::preventStrayRequests for Laravel's client). A test
// needing a provider answer fakes the adapter's callStripe* seam ; a forgotten one fails loudly instead of calling out.
\Stripe\ApiRequestor::setHttpClient(new class implements \Stripe\HttpClient\ClientInterface
{
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        throw new \Stripe\Exception\ApiConnectionException("Real Stripe call refused in tests : $method ".parse_url($absUrl, PHP_URL_PATH));
    }
});

// Never a business database : a MySQL run names its ephemeral base explicitly (leezr_test_* / leezr_recette_*), RefreshDatabase
// would otherwise wipe DEV.
if (getenv('DB_CONNECTION') === 'mysql' && ! preg_match('/^leezr_(test|recette)_[a-z0-9_]+$/', (string) getenv('DB_DATABASE'))) {
    fwrite(STDERR, "Refused : a MySQL test run needs DB_DATABASE=leezr_test_* or leezr_recette_* (an ephemeral base), never a business one.\n");
    exit(2);
}

$storage = dirname(__DIR__).'/storage';
$run = preg_replace('/[^A-Za-z0-9_-]/', '', (string) (getenv('TEST_RUN_ID') ?: getmypid().'-'.bin2hex(random_bytes(4))));
$root = "$storage/framework/testing/runs/$run";

foreach (['app/private', 'app/public', 'app/quarantine', 'framework/cache/data', 'framework/sessions', 'framework/views', 'framework/testing'] as $dir) {
    is_dir("$root/$dir") || mkdir("$root/$dir", 0777, true);
}
foreach (['fonts', 'logs'] as $shared) {
    is_link("$root/$shared") || symlink("$storage/$shared", "$root/$shared");
}

$set = function (string $key, string $value): void {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
};
$set('LARAVEL_STORAGE_PATH', $root);
if (getenv('REDIS_PREFIX') === false) {
    $set('REDIS_PREFIX', "leezr-test-$run-");
}

register_shutdown_function(function () use ($root): void {
    if (getenv('TEST_KEEP_STORAGE')) {
        return;
    }
    foreach (['fonts', 'logs'] as $shared) {
        is_link("$root/$shared") && unlink("$root/$shared"); // never follow a shared link while deleting
    }
    (new Illuminate\Filesystem\Filesystem)->deleteDirectory($root);
});
