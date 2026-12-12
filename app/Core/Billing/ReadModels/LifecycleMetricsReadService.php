<?php

namespace App\Core\Billing\ReadModels;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ADR-968.2 — churn and trial conversion, computed ONLY from the lifecycle journal (subscription_lifecycle_events), never
 * from status + updated_at. The state of a subscription at an instant is the target status of its last event at or before
 * that instant. A window that starts before the journal's history (its baseline) is flagged history_complete = false.
 *
 * CHURN over (from, to] — customer and revenue :
 *  - initial population : companies with a PAYING subscription (active, past_due) at `from` ;
 *  - churned : of them, those with no paying, trialing or suspended subscription at `to` AND an effective loss in the window
 *    (event cancelled — reasons customer_immediate, end_of_period, dunning, gateway — or expired). A supersession (plan
 *    change, checkout) is never a loss ; a suspension is temporary (not churn) ; a company paying again at `to` is
 *    « reactivated », not churned ;
 *  - customer churn = churned / population ; revenue churn PER CURRENCY = Σ recurring monthly amount at `from` of the churned
 *    / Σ recurring monthly amount at `from` of the population (never across currencies).
 *
 * TRIAL CONVERSION for a cohort of trials STARTED in [from, to) — outcome at the reference instant :
 *  converted (the trial, or the subscription that replaced it, reached a paid active state) · to_free (replaced by a
 *  subscription with a zero recurring amount) · expired · cancelled · ended_unpaid (trial ended on an unpaid invoice, not yet
 *  paid) · running (still in trial). rate = converted / decided (cohort − running). One outcome per trial (no double count).
 */
final class LifecycleMetricsReadService
{
    private const PAYING = ['active', 'past_due'];

    private const PRESENT = ['active', 'past_due', 'trialing', 'suspended', 'pending_payment'];

    /** @return array<string, mixed> */
    public function churn(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        [$from, $to] = [CarbonImmutable::instance($from)->utc(), CarbonImmutable::instance($to)->utc()];
        $events = $this->events($to);
        $atFrom = $this->stateAt($events, $from);
        $atTo = $this->stateAt($events, $to);

        $population = []; // company => [currency => monthly]
        foreach ($atFrom as $e) {
            if (in_array($e->to_status, self::PAYING, true)) {
                $population[$e->company_id][$e->currency ?? '?'] = ($population[$e->company_id][$e->currency ?? '?'] ?? 0) + (int) $e->monthly_amount_cents;
            }
        }
        $presentAtTo = [];
        $payingAtTo = [];
        foreach ($atTo as $e) {
            if (in_array($e->to_status, self::PRESENT, true)) {
                $presentAtTo[$e->company_id] = true;
            }
            if (in_array($e->to_status, self::PAYING, true)) {
                $payingAtTo[$e->company_id] = true;
            }
        }
        $lossInWindow = $events->filter(fn ($e) => in_array($e->event, ['cancelled', 'expired'], true) && $e->at > $from && $e->at <= $to)->pluck('company_id')->flip();

        $churned = [];
        $reactivated = 0;
        foreach ($population as $company => $amounts) {
            if (! isset($presentAtTo[$company]) && isset($lossInWindow[$company])) {
                $churned[$company] = $amounts;
            } elseif (isset($payingAtTo[$company]) && isset($lossInWindow[$company])) {
                $reactivated++;
            }
        }
        $revenue = [];
        foreach ($population as $amounts) {
            foreach ($amounts as $cur => $m) {
                $revenue[$cur]['initial_mrr_cents'] = ($revenue[$cur]['initial_mrr_cents'] ?? 0) + $m;
                $revenue[$cur]['churned_mrr_cents'] ??= 0;
            }
        }
        foreach ($churned as $amounts) {
            foreach ($amounts as $cur => $m) {
                $revenue[$cur]['churned_mrr_cents'] += $m;
            }
        }
        foreach ($revenue as $cur => $r) {
            $revenue[$cur]['rate'] = $r['initial_mrr_cents'] > 0 ? round($r['churned_mrr_cents'] / $r['initial_mrr_cents'], 4) : null;
        }
        ksort($revenue);

        return ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'history_complete' => $this->historyStart() !== null && $this->historyStart() <= $from,
            'history_start' => $this->historyStart()?->toIso8601String(), 'initial_companies' => count($population), 'churned_companies' => count($churned),
            'reactivated_companies' => $reactivated, 'customer_rate' => count($population) > 0 ? round(count($churned) / count($population), 4) : null, 'revenue' => $revenue];
    }

    /** @return array<string, mixed> */
    public function trialConversion(\DateTimeInterface $from, \DateTimeInterface $to, ?\DateTimeInterface $asOf = null): array
    {
        [$from, $to] = [CarbonImmutable::instance($from)->utc(), CarbonImmutable::instance($to)->utc()];
        $asOf = CarbonImmutable::instance($asOf ?? now())->utc();
        $events = $this->events($asOf);
        $bySub = $events->groupBy('subscription_id');
        $cohort = $events->filter(fn ($e) => $e->event === 'trial_started' && $e->at >= $from && $e->at < $to)->pluck('subscription_id')->unique();

        $outcomes = array_fill_keys(['converted', 'to_free', 'expired', 'cancelled', 'ended_unpaid', 'running'], 0);
        foreach ($cohort as $sub) {
            $outcomes[$this->outcome((int) $sub, $bySub)]++;
        }
        $decided = $cohort->count() - $outcomes['running'];

        return ['cohort_from' => $from->toIso8601String(), 'cohort_to' => $to->toIso8601String(), 'as_of' => $asOf->toIso8601String(),
            'history_complete' => $this->historyStart() !== null && $this->historyStart() <= $from, 'history_start' => $this->historyStart()?->toIso8601String(),
            'trials' => $cohort->count(), 'outcomes' => $outcomes, 'rate' => $decided > 0 ? round($outcomes['converted'] / $decided, 4) : null];
    }

    private function outcome(int $sub, Collection $bySub, int $depth = 0): string
    {
        $evs = $bySub->get($sub, collect());
        if ($evs->contains('event', 'converted')) {
            return 'converted';
        }
        $superseded = $evs->firstWhere('event', 'superseded');
        if ($superseded && $depth < 5 && ($next = json_decode((string) $superseded->metadata, true)['replaced_by'] ?? null)) {
            $nextEvs = $bySub->get((int) $next, collect());
            if ($nextEvs->contains(fn ($e) => in_array($e->to_status, self::PAYING, true) && (int) $e->monthly_amount_cents > 0)) {
                return 'converted';
            }
            if ($nextEvs->isNotEmpty() && (int) $nextEvs->last()->monthly_amount_cents === 0 && ! in_array($nextEvs->last()->to_status, ['trialing'], true)) {
                return 'to_free';
            }

            return $this->outcome((int) $next, $bySub, $depth + 1);
        }
        $last = $evs->last();

        return match (true) {
            $last === null || $last->to_status === 'trialing' => 'running',
            $last->event === 'trial_expired' || $last->to_status === 'expired' => 'expired',
            $last->to_status === 'past_due' => 'ended_unpaid',
            default => 'cancelled',
        };
    }

    /** Earliest instant from which the journal is complete (its baseline, or the first live event when installed empty). */
    public function historyStart(): ?CarbonImmutable
    {
        $at = DB::table('subscription_lifecycle_events')->where('source', '!=', 'audit_backfill')->min('occurred_at');

        return $at ? CarbonImmutable::parse($at, 'UTC') : null;
    }

    private function events(CarbonImmutable $until): Collection
    {
        return DB::table('subscription_lifecycle_events')->where('occurred_at', '<=', $until)->orderBy('occurred_at')->orderBy('id')
            ->get(['id', 'subscription_id', 'company_id', 'event', 'to_status', 'monthly_amount_cents', 'currency', 'metadata', 'occurred_at'])
            ->each(fn ($e) => $e->at = CarbonImmutable::parse($e->occurred_at, 'UTC'));
    }

    /** @return Collection<int, object> the last event of each subscription at or before $t */
    private function stateAt(Collection $events, CarbonImmutable $t): Collection
    {
        return $events->filter(fn ($e) => $e->at <= $t)->groupBy('subscription_id')->map(fn ($g) => $g->last())->values();
    }
}
