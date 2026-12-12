<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Dashboard\Contracts\WidgetLayoutDefaults;
use App\Modules\Dashboard\Contracts\WidgetManifest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ADR-855 (Leezr 5.0 cockpit) — « Essais qui se terminent » : current subscriptions in trial, soonest end first.
 * Status and dates only (no amount) → `view_companies`, like the companies list. Read-only.
 */
class PlatformTrialsEndingWidget implements WidgetManifest
{
    use WidgetLayoutDefaults;

    public function key(): string { return 'platform.trials_ending'; }
    public function module(): string { return 'platform.companies'; }
    public function layout(): array { return ['default_w' => 4, 'default_h' => 4, 'min_w' => 3, 'max_w' => 8, 'min_h' => 2, 'max_h' => 8]; }
    public function category(): string { return 'companies'; }
    public function component(): string { return 'PlatformTrialsEnding'; }
    public function tags(): array { return ['trial', 'subscriptions']; }
    public function labelKey(): string { return 'platform.widgets.trialsEnding'; }
    public function descriptionKey(): string { return 'platform.widgets.trialsEndingDesc'; }
    public function audience(): string { return 'platform'; }
    public function scope(): string { return 'global'; }
    public function resolution(): string { return 'server'; }
    // it LISTS companies (names) : view_companies ; the trial counts of the billing KPIs stay under view_billing
    public function permissions(): array { return ['view_companies']; }
    public function capabilities(): array { return []; }
    public function defaultConfig(): array { return []; }
    public function archetypes(): ?array { return null; }

    public function resolve(array $context): array
    {
        try {
            $now = Carbon::now();
            $rows = DB::table('subscriptions')
                ->join('companies', 'companies.id', '=', 'subscriptions.company_id')
                ->where('subscriptions.is_current', 1)->where('subscriptions.status', 'trialing')
                ->whereNotNull('subscriptions.trial_ends_at')
                ->orderBy('subscriptions.trial_ends_at')
                ->limit(12)
                ->get(['companies.id', 'companies.name', 'companies.status as company_status', 'subscriptions.plan_key', 'subscriptions.trial_ends_at']);

            // ADR-968.6 — the EFFECTIVE situation at the reference instant, not the stored status alone : a trial whose end has
            // passed is no longer running even while billing:expire-trials (or dunning, for a paid trial) has not settled it yet
            $trialing = fn () => DB::table('subscriptions')->where('is_current', 1)->where('status', 'trialing');

            return [
                'total' => $trialing()->where(fn ($q) => $q->whereNull('trial_ends_at')->orWhere('trial_ends_at', '>', $now))->count(),
                'ending_7d' => $trialing()->where('trial_ends_at', '>', $now)->where('trial_ends_at', '<=', $now->copy()->addDays(7))->count(),
                'ended_unsettled' => $trialing()->where('trial_ends_at', '<=', $now)->count(),
                'as_of' => $now->toIso8601String(),
                'items' => $rows->map(fn ($r) => [
                    'company_id' => $r->id,
                    'name' => $r->name,
                    'plan_key' => $r->plan_key,
                    'trial_ends_at' => Carbon::parse($r->trial_ends_at)->toIso8601String(),
                    'days_left' => (int) $now->copy()->startOfDay()->diffInDays(Carbon::parse($r->trial_ends_at)->startOfDay(), false),
                    'ended' => Carbon::parse($r->trial_ends_at)->lessThanOrEqualTo($now),
                ])->values()->all(),
            ];
        } catch (\Throwable $e) {
            return ['error' => true];
        }
    }
}
