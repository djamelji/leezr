#!/usr/bin/env bash
# ADR-946 — after the rotation of the Platform sender mailbox : DEV check (read only, no message sent).
# SMTP handshake + AUTH with the settings stored in Platform (EmailService::testConnection, same as
# Platform › E-mail › Réglages › « Tester la connexion »), then the pending queue / failed jobs counts.
# Prints OK / FAIL and the server message only — never a host credential.
set -euo pipefail
ssh -o BatchMode=yes leezr-dev 'cd /var/www/clients/client1/web3/current && /usr/bin/php8.4 -r "
require \"vendor/autoload.php\"; \$a=require \"bootstrap/app.php\"; \$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\$r=app(App\Core\Email\EmailService::class)->testConnection();
echo \"smtp: \", \$r[\"success\"]?\"OK\":\"FAIL\", \" (\", substr(preg_replace(\"/[^ -~]/\",\"\",\$r[\"message\"]),0,120), \")\n\";
echo \"queue jobs=\", DB::table(\"jobs\")->count(), \" failed=\", DB::table(\"failed_jobs\")->count(), \"\n\";"'
