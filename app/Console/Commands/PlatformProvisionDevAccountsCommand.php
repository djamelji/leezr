<?php

namespace App\Console\Commands;

use App\Core\System\SeedCredentials;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Console\Command;

/**
 * DEV security gate (doc 43) — EXPLICIT provisioning of the Platform development accounts (dev@ / prod@leezr.com),
 * formerly seeded with a public password by every synchronisation. Isolated environments only (testing, or local on
 * a loopback / socket database) ; the password comes from a file and must not be public ; existing accounts are left
 * untouched unless --reset-existing is given (still isolated only). Never prints the password.
 */
class PlatformProvisionDevAccountsCommand extends Command
{
    protected $signature = 'platform:provision-dev-accounts {--password-file= : file holding the password (never on the command line)} {--reset-existing : also set the password of existing dev accounts (isolated only)}';

    protected $description = 'Provision the Platform development accounts on an isolated environment (password from a file)';

    public const ACCOUNTS = [['dev@leezr.com', 'Dev', 'Admin'], ['prod@leezr.com', 'Prod', 'Admin']];

    public function handle(): int
    {
        if (! SeedCredentials::isolated()) {
            $this->error('Refused : not an isolated environment (APP_ENV local/testing on a local database only).');

            return self::FAILURE;
        }
        $file = (string) $this->option('password-file');
        $password = $file !== '' && is_readable($file) ? trim((string) file_get_contents($file)) : null;
        if (SeedCredentials::isPublic($password)) {
            $this->error('Refused : --password-file missing, unreadable, shorter than 12 characters or a public value.');

            return self::FAILURE;
        }
        $role = PlatformRole::where('key', 'admin')->first();
        foreach (self::ACCOUNTS as [$email, $first, $last]) {
            $u = PlatformUser::where('email', $email)->first();
            if (! $u) {
                $u = PlatformUser::create(['email' => $email, 'first_name' => $first, 'last_name' => $last, 'password' => $password]);
                $role && $u->roles()->attach($role->id);
                $this->line("created {$email}");
            } elseif ($this->option('reset-existing')) {
                $u->forceFill(['password' => $password])->save();
                $this->line("password reset {$email}");
            } else {
                $this->line("kept {$email} (existing, untouched)");
            }
        }

        return self::SUCCESS;
    }
}
