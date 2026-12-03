<?php
// One-off DEV maintenance (ADR-934.4) — the EXACT account set deploy:preflight refuses : every platform_users row, and
// the users rows whose e-mail is a seeded one or ends with @leezr.test (limit 200), accepting a known public value
// (App\Core\System\SeedCredentials::PUBLIC_VALUES, loaded by auto_prepend_file). Prints ids and counts only.
//   php -d auto_prepend_file=SeedCredentials.php dev-934-targets.php <mysql-option-file> <DeployPreflightCommand.php>
$ini = parse_ini_file($argv[1], true, INI_SCANNER_RAW)['client'];
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $ini['host'], $ini['port'], $ini['database']), $ini['user'], trim($ini['password'], '"\''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
preg_match('/SEEDED_EMAILS\s*=\s*\[(.*?)\];/s', file_get_contents($argv[2]), $m) or exit("seeded list not found\n");
preg_match_all("/'([^']+)'/", $m[1], $e);
$public = function ($h) {
    foreach (\App\Core\System\SeedCredentials::PUBLIC_VALUES as $v) {
        if (is_string($h) && $h !== '' && password_verify($v, $h)) {
            return true;
        }
    }

    return false;
};
$t = ['platform_users' => [], 'users' => []];
$privatePlatform = 0;
foreach ($pdo->query('SELECT id, password FROM platform_users') as $r) {
    $public($r['password']) ? $t['platform_users'][] = (int) $r['id'] : $privatePlatform++;
}
$in = implode(',', array_map([$pdo, 'quote'], $e[1]));
foreach ($pdo->query("SELECT id, password FROM users WHERE email IN ({$in}) OR email LIKE '%@leezr.test' LIMIT 200") as $r) {
    $public($r['password']) && $t['users'][] = (int) $r['id'];
}
$only = [];
foreach ($t as $table => $ids) {
    $ids && $only[] = "--only={$table}:".implode(',', $ids);
}
echo implode(' ', $only), "\n";
printf("targets=%d platform=%d company=%d platform_private_remaining=%d\n", count($t['platform_users']) + count($t['users']), count($t['platform_users']), count($t['users']), $privatePlatform);
