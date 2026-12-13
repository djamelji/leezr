<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use App\Core\Audit\AuditAction;
use App\Core\Billing\LedgerEntry;
use App\Modules\Dashboard\PeriodParser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Mission 2 (strict reproduction of the owner's mock-up, ChatGPT arbitration D2) — the two REAL series the Command
 * Center's graph and activity scenes draw. Never an invented point : a day / an hour is either measured (a number, 0
 * included) or not covered (null).
 *
 *  - collectedDaily30d : cash received (ledger CASH payment_received, TTC — the canonical source of billing.collected_30d
 *    and billing.collected_month, ADR-968.9) per CALENDAR DAY in the billing reporting time zone, the 30 days ending
 *    today (today partial, said so). One currency : several currencies are never summed nor converted — the series is
 *    then unavailable (multi_currency_not_split), as billing.mrr_history. The comparison is the previous 30 complete
 *    days ; no variation when that total is 0. It is NOT the MRR (recurring) : collected cash only.
 *  - loginsHourly24h : SUCCESSFUL sign-ins of company users (company audit log auth.login) per HOUR, the 24 hours ending
 *    with the current one, labelled in the reporting time zone (a DST change shows two « 02:00 » or none : real hours).
 *    Counts only, no identifier ever leaves. Connections, NOT distinct people. An hour before the first sign-in ever
 *    recorded is not covered (null), never a zero.
 */
final class CockpitSeries
{
    public const DAYS = 30;

    public const HOURS = 24;

    /** @return array{value?: array, quality?: string, reason?: string} */
    public static function collectedDaily30d(?CarbonImmutable $now = null): array
    {
        $tz = PeriodParser::timezone();
        $now = ($now ?? CarbonImmutable::now())->setTimezone($tz);
        $from = $now->startOfDay()->subDays(self::DAYS - 1);   // day 1 of the window, 00:00 local
        $previous = $from->subDays(self::DAYS);                  // the comparable window before it

        $rows = LedgerEntry::withoutCompanyScope()
            ->where('entry_type', 'payment_received')->where('account_code', 'CASH')
            ->where('recorded_at', '>=', $previous->utc())->where('recorded_at', '<=', $now->utc())
            ->get(['recorded_at', 'debit', 'currency']);

        $currencies = $rows->map(fn ($r) => strtoupper((string) $r->currency))->unique()->values();
        if ($currencies->count() > 1) {
            return ['quality' => 'unavailable', 'reason' => 'multi_currency_not_split'];
        }

        $days = [];
        for ($d = $from; $d->lte($now); $d = $d->addDay()) {
            $days[$d->toDateString()] = 0;
        }
        $previousTotal = 0;
        foreach ($rows as $r) {
            $at = CarbonImmutable::parse($r->recorded_at, 'UTC')->setTimezone($tz);
            $cents = (int) round((float) $r->debit);
            if ($at->lt($from)) {
                $previousTotal += $cents;
            } elseif (isset($days[$at->toDateString()])) {
                $days[$at->toDateString()] += $cents;
            }
        }
        $total = array_sum($days);

        return ['value' => [
            'labels' => array_keys($days),
            'series' => array_values($days),
            'currency' => $currencies->first() ?? self::platformCurrency(),
            'total' => $total,
            'previous_total' => $previousTotal,
            'variation' => $previousTotal > 0 ? round(($total - $previousTotal) / $previousTotal * 100, 1) : null,
            'partial_last' => true,
            'timezone' => $tz,
        ]];
    }

    /** @return array{value: array} */
    public static function loginsHourly24h(?CarbonImmutable $now = null): array
    {
        $tz = PeriodParser::timezone();
        $now = ($now ?? CarbonImmutable::now())->utc();
        $from = $now->startOfHour()->subHours(self::HOURS - 1);

        // index (action, created_at) — ADR migration 2027_01_16_000100 : a platform-wide range read, never a full scan
        $counts = DB::table('company_audit_logs')
            ->where('action', AuditAction::LOGIN)
            ->where('created_at', '>=', $from)->where('created_at', '<=', $now)
            ->pluck('created_at')
            ->countBy(fn ($at) => CarbonImmutable::parse($at, 'UTC')->startOfHour()->toIso8601String());

        $first = DB::table('company_audit_logs')->where('action', AuditAction::LOGIN)->min('created_at');
        $coveredFrom = $first ? CarbonImmutable::parse($first, 'UTC')->startOfHour() : null;

        $labels = [];
        $series = [];
        for ($h = $from; $h->lte($now); $h = $h->addHour()) {
            $labels[] = $h->setTimezone($tz)->format('Y-m-d\TH:00');
            $series[] = $coveredFrom && $h->gte($coveredFrom) ? (int) ($counts[$h->toIso8601String()] ?? 0) : null;
        }

        return ['value' => ['labels' => $labels, 'series' => $series, 'timezone' => $tz]];
    }

    private static function platformCurrency(): ?string
    {
        $c = config('billing.default_currency');

        return is_string($c) && $c !== '' ? strtoupper($c) : null;
    }
}
