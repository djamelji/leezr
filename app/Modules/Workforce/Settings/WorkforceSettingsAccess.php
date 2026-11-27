<?php

namespace App\Modules\Workforce\Settings;

/**
 * ADR-914 phase A (DP-4 = b) — who may READ the Workforce settings (Paramètres RH, Organisation, rules, time policies,
 * acts catalogue). The general consultation right `workforce.view` no longer opens them on its own : the reader must
 * ALSO hold a permission that configures something there. No new permission ; nothing is widened (the AND with
 * `workforce.view` keeps every former refusal). Writes keep their own, finer permissions.
 *
 * Shared referentials read by operational screens (departments, job roles, week start) are NOT settings : they keep
 * `workforce.view`, so the planning, the people directory and the hiring keep working.
 */
final class WorkforceSettingsAccess
{
    public const BASE = 'workforce.view';

    /** at least one of these, on top of BASE */
    public const CONFIGURE = ['workforce.admin', 'workforce.manage', 'settings.manage', 'workforce_contract.view', 'workforce_signature.admin'];

    /** route middleware : BASE (AND) + one of CONFIGURE (OR) */
    public static function middleware(): array
    {
        return [
            'company.access:use-permission,'.self::BASE,
            'company.access:use-any-permission,'.implode('|', self::CONFIGURE),
        ];
    }
}
