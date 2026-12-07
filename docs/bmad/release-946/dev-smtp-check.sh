#!/usr/bin/env bash
# ADR-946 — after the rotation of the Platform sender mailbox : DEV check, no secret ever printed.
#   dev-smtp-check.sh                 → SMTP handshake + AUTH with the settings stored in Platform (no message sent),
#                                       same as Platform › E-mail › Réglages › « Tester la connexion » ; queue counts.
#   dev-smtp-check.sh --send <email>  → also sends ONE real test e-mail through the normal e-mail service (same path as
#                                       Platform › E-mail › Santé › « Envoyer un test ») to an address ALREADY in the DEV
#                                       recipient allowlist (refused otherwise) ; prints the message id and log status.
#                                       Then check SPF / DKIM / DMARC with « Afficher l'original » in the mailbox.
# PROD : use the two Platform screens above (the allowlist does not apply in production).
set -euo pipefail
TO=""
if [ "${1:-}" = "--send" ]; then
  TO=${2:?address required}
  [[ "$TO" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || { echo "invalid address" >&2; exit 2; }
fi
ssh -o BatchMode=yes leezr-dev "cd /var/www/clients/client1/web3/current && f=\$(mktemp) && cat > \$f && /usr/bin/php8.4 \$f '$TO'; s=\$?; rm -f \$f; exit \$s" <<'PHP'
<?php
require 'vendor/autoload.php'; $a = require 'bootstrap/app.php'; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$r = app(App\Core\Email\EmailService::class)->testConnection();
echo 'smtp: ', $r['success'] ? 'OK' : 'FAIL', ' (', substr(preg_replace('/[^ -~]/', '', (string) $r['message']), 0, 120), ")\n";
$to = (string) ($argv[1] ?? '');
if ($to !== '' && $r['success']) {
    if (! App\Core\Email\RecipientAllowlist::allows($to)) { echo "send: REFUSED (address not in the DEV allowlist)\n"; exit(3); }
    $n = new App\Notifications\Email\ManualEmailNotification('Leezr — contrôle après rotation SMTP', '<p>Contrôle après rotation — '.now()->format('Y-m-d H:i:s T').'</p>');
    $log = app(App\Core\Email\EmailService::class)->send($n, new App\Core\Email\EmailRecipient($to, 'Contrôle SMTP'), 'health.deliverability_test', null, ['health_test' => true]);
    echo 'send: message_id=', $log->message_id, ' status=', $log->fresh()?->status ?? '?', "\n";
}
echo 'queue jobs=', Illuminate\Support\Facades\DB::table('jobs')->count(), ' failed=', Illuminate\Support\Facades\DB::table('failed_jobs')->count(), "\n";
PHP
