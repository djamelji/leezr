<?php

namespace Database\Seeders;

use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Modules\ModuleRegistry;
use App\Core\Settings\MaintenanceSettingsPayload;
use App\Core\Settings\SessionSettingsPayload;
use App\Core\System\SystemSync;
use App\Core\Theme\ThemePayload;
use App\Core\Typography\BundledFontFamilies;
use App\Core\Typography\TypographyPayload;
use App\Platform\Models\PlatformFontFamily;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformSetting;
use App\Platform\Models\PlatformUser;
use App\Platform\RBAC\PlatformPermissionCatalog;
use Illuminate\Database\Seeder;

class PlatformSeeder extends Seeder
{
    public function run(): void
    {
        // Sync module registry → platform_modules (must run before permissions)
        ModuleRegistry::sync();

        // ADR-167a: Jobdomain is a structural invariant — seed catalog
        JobdomainRegistry::sync();

        // ADR-169 Phase 3: Sync document type catalog
        \App\Core\Documents\DocumentTypeCatalog::sync();

        // Create permissions from catalog (module-driven, single source of truth)
        $freshPermissions = PlatformPermissionCatalog::sync();

        // ADR-832 — role names are editable in Platform › Roles : written at creation only.
        // super_admin is structural (no pivot : PlatformUser::hasPermission bypasses).
        $superAdmin = SystemSync::reconcile('platform_roles', PlatformRole::class, ['key' => 'super_admin'], createOnly: ['name' => 'Super Admin']);
        $admin = SystemSync::reconcile('platform_roles', PlatformRole::class, ['key' => 'admin'], createOnly: ['name' => 'Admin']);

        // ADR-832 — the admin role is OFFERED every catalog permission once (new permissions of a deployment
        // included) ; a permission an administrator removed from it in Platform is never re-imposed.
        // ADR-852 — EXCEPT the permissions decided « granted explicitly only » (two-operator procedures) : never offered
        // automatically, even to admin (ADR-846 : exceptional company data export).
        $byKey = array_diff_key(PlatformPermission::pluck('id', 'key')->all(), array_flip(\App\Platform\RBAC\PlatformPermissionCatalog::notOfferedToAdmin())); // ADR-863 : + catalog read-only rights
        $attach = SystemSync::offerMembers('platform_role_permission', 'admin', array_keys($byKey),
            $admin->permissions()->pluck('platform_permissions.key')->all(), $freshPermissions, $admin->wasRecentlyCreated);
        if ($attach !== []) {
            $admin->permissions()->syncWithoutDetaching(array_map(fn ($k) => $byKey[$k], $attach));
        }

        // DEV security gate (doc 43) — the Platform owner account is CREATED once (env LEEZR_PLATFORM_ADMIN_PASSWORD when
        // strong, otherwise a strong random value reset by « forgot password »). A synchronisation NEVER rewrites its
        // credentials (any APP_ENV) and never grants a role to an EXISTING account. The former dev@ / prod@ test admins
        // are no longer seeded here : `platform:provision-dev-accounts` (isolated environments, password from a file).
        $adminExists = PlatformUser::where('email', 'admin@leezr.com')->exists();
        if (! $adminExists) {
            $configured = (string) env('LEEZR_PLATFORM_ADMIN_PASSWORD', '');
            $user = PlatformUser::create([
                'email' => 'admin@leezr.com', 'first_name' => 'Djamel', 'last_name' => 'Ji', // ADR-832 : profile written at creation only
                'password' => \App\Core\System\SeedCredentials::isPublic($configured) ? \App\Core\System\SeedCredentials::forNewAccount() : $configured,
            ]);
            $user->roles()->attach($superAdmin->id);
        }

        // Seed platform settings singleton (idempotent — only creates if missing)
        if (PlatformSetting::query()->count() === 0) {
            PlatformSetting::create([
                'theme' => ThemePayload::defaults()->toArray(),
                'session' => SessionSettingsPayload::defaults()->toArray(),
                // R2.1 LEEZR ONE : local source, no family chosen → the bundled interface font (Inter, no network).
                // Only for a new platform (this block runs when no settings exist) : a saved choice is never touched.
                'typography' => TypographyPayload::defaults()->toArray(),
                'maintenance' => MaintenanceSettingsPayload::defaults()->toArray(),
            ]);
        }

        // Seed email SMTP + IMAP credentials (idempotent — always update to latest)
        $instance = PlatformSetting::instance();
        $currentEmail = $instance->email ?? [];

        // SÉCURITÉ : aucun secret email en dur. Les identifiants SMTP/IMAP viennent
        // de l'environnement (jamais committés). Seedé uniquement si un host est fourni.
        $smtpHost = env('LEEZR_SMTP_HOST', '');
        if (empty($currentEmail['smtp_host']) && $smtpHost !== '') {
            $instance->update([
                'email' => array_merge($currentEmail, [
                    'smtp_host' => $smtpHost,
                    'smtp_port' => (int) env('LEEZR_SMTP_PORT', 587),
                    'smtp_encryption' => env('LEEZR_SMTP_ENCRYPTION', 'tls'),
                    'smtp_username' => env('LEEZR_SMTP_USERNAME', 'admin@leezr.com'),
                    'smtp_password' => env('LEEZR_SMTP_PASSWORD', ''),
                    'imap_host' => env('LEEZR_IMAP_HOST', $smtpHost),
                    'imap_port' => (int) env('LEEZR_IMAP_PORT', 993),
                    'imap_encryption' => env('LEEZR_IMAP_ENCRYPTION', 'ssl'),
                    'imap_username' => env('LEEZR_IMAP_USERNAME', 'admin@leezr.com'),
                    'imap_password' => env('LEEZR_IMAP_PASSWORD', ''),
                    'imap_folder' => 'INBOX',
                    'from_email' => env('LEEZR_MAIL_FROM', 'admin@leezr.com'),
                    'from_name' => 'Leezr',
                ]),
            ]);
        }

        // Seed default font families (idempotent)
        PlatformFontFamily::firstOrCreate(
            ['slug' => 'public-sans'],
            ['name' => 'Public Sans', 'source' => 'google', 'is_enabled' => true],
        );
        PlatformFontFamily::firstOrCreate(
            ['slug' => 'poppins'],
            ['name' => 'Poppins', 'source' => 'google', 'is_enabled' => true],
        );
        // R2.1 : the bundled interface font, selectable in Platform › Typographie (files : resources/fonts/inter)
        PlatformFontFamily::firstOrCreate(
            ['slug' => BundledFontFamilies::DEFAULT_SLUG],
            ['name' => 'Inter', 'source' => 'local', 'is_enabled' => true],
        );
    }
}
