<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Policies\CompanyPolicyResolver;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimePolicy;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Carbon\Carbon;

/**
 * P0 présence — THE effective presence parameters of an employee on a day, in one place (no threshold in a component).
 *
 * Resolution, key by key (a null value inherits) :
 *   policy picked for the employee (employee exception > position > company, TimePolicyResolver)
 *   → the company default time policy
 *   → the company rule `workforce.<key>` (CompanyPolicy), itself falling back to the Market rule set (CompanyPolicyResolver)
 *   → the product default below.
 *
 * The DEFAULTS are product choices, not legal rules (documented in docs/bmad/leezr-workforce-6/p0-presence/) :
 * 15 min of arrival tolerance was already the timesheet engine's default ; the alert delays are operational choices a
 * company changes in Réglages › Temps de travail. Only mode A (hourly punch) produces punch incidents : mode B (daily
 * declaration) and mode C (no punch) are not subject to punching, an absence of punch is never an anomaly for them.
 */
final class PresenceRules
{
    public const KEYS = [
        'arrival_tolerance_minutes' => 15,
        'departure_tolerance_minutes' => 15,
        'employee_reminder_after_minutes' => 15,
        'manager_alert_after_minutes' => 30,
        'escalation_after_minutes' => 120,
        'missing_clock_out_after_minutes' => 120,
        'flag_unplanned_work' => true,
        'employee_reminder_enabled' => true,
    ];

    /** Bounds accepted by the editor (minutes). */
    public const MAX_MINUTES = 720;

    /** @var array<string, array<string, mixed>> */
    private static array $memo = [];

    public static function flush(): void
    {
        self::$memo = [];
    }

    /** @return array{mode: string, policy_id: ?int, origin: array<string, string>}&array<string, mixed> */
    public static function for(Employee $employee, string $day): array
    {
        $memoKey = $employee->id.'|'.$day;
        if (isset(self::$memo[$memoKey])) {
            return self::$memo[$memoKey];
        }
        $time = TimePolicyResolver::at($employee, $day);
        $picked = $time['policy_id'] ? TimePolicy::withoutGlobalScopes()->where('company_id', $employee->company_id)->find($time['policy_id']) : null;
        $default = TimePolicy::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('is_default', true)->first();
        $at = Carbon::parse($day);
        $resolver = app(CompanyPolicyResolver::class);

        $out = ['mode' => $time['mode'], 'policy_id' => $time['policy_id'], 'policy_origin' => $time['origin'], 'origin' => []];
        foreach (self::KEYS as $key => $fallback) {
            [$value, $origin] = [null, 'default'];
            foreach ([[$picked, $time['origin']], [$default, 'company']] as [$policy, $from]) {
                $v = self::policyValue($policy, $key);
                if ($v !== null) {
                    [$value, $origin] = [$v, $from === 'builtin' ? 'company' : $from];
                    break;
                }
            }
            if ($value === null) {
                $v = $resolver->get((int) $employee->company_id, 'workforce', $key, $at);
                if ($v !== null && ! is_array($v)) {
                    [$value, $origin] = [$v, 'company_rule'];
                } elseif (is_array($v) && array_key_exists('value', $v)) {
                    [$value, $origin] = [$v['value'], 'company_rule'];
                }
            }
            $value ??= $fallback;
            $out[$key] = is_bool($fallback) ? (bool) $value : max(0, min(self::MAX_MINUTES, (int) $value));
            $out['origin'][$key] = $origin;
        }

        return self::$memo[$memoKey] = $out;
    }

    private static function policyValue(?TimePolicy $policy, string $key): mixed
    {
        if (! $policy) {
            return null;
        }
        $raw = $policy->getAttributes()['presence_rules'] ?? null; // column added by the P0 migration (absent = inherit)
        $rules = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return is_array($rules) ? ($rules[$key] ?? null) : null;
    }
}
