<?php

namespace App\Console\Commands;

use App\Core\Billing\ContractedPriceEvidence;
use App\Core\Billing\Subscription;
use Illuminate\Console\Command;

/**
 * Billing audit lot 3 (ADR-962.86) — contracted-price RECONCILIATION REPORT, dry-run by default, idempotent.
 *
 * Replaces the ADR-589 reconstruction, which OVERWROTE the contracted amount with the first invoice's plan line (a
 * prorated, discounted or coupon period could become the contract). Here an amount is NEVER changed :
 *   - reliable         : provenance already reliable, nothing to do ;
 *   - proven           : the subscription's own history (proven_by_history) or the price published on its subscription
 *                        day (proven_by_catalog_at_subscription) proves the snapshot → --apply promotes the provenance
 *                        (ContractedPriceEvidence::promote : amount untouched, audited before/after) ;
 *   - contradicted     : history_mismatch / catalog_mismatch — evidence disagrees with the snapshot, never overridden ;
 *                        stays in tariff review for an explicit decision ;
 *   - indeterminable   : missing_snapshot / no_billing_history / no_full_period_invoice — nothing proves or disproves ;
 *                        goes to the GROUPED confirmation of Platform (pricing governance), never one-by-one review.
 * A second run after --apply reports the promoted ones as `reliable` : idempotent.
 */
class ReconstructContractedPriceCommand extends Command
{
    protected $signature = 'billing:reconcile-contracted-prices
        {--apply : Promote the PROVEN provenances (amounts are never changed) ; default is a dry-run report}
        {--json : Machine-readable report}';

    protected $aliases = ['billing:reconstruct-contracted-price'];

    protected $description = 'Contracted-price reconciliation report : reliable / proven / contradicted / indeterminable (dry-run by default, never changes an amount)';

    private const CONTRADICTED = ['history_mismatch', 'catalog_mismatch'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $report = ['mode' => $apply ? 'apply' : 'dry-run', 'counts' => ['reliable' => 0, 'proven' => 0, 'promoted' => 0, 'contradicted' => 0, 'indeterminable' => 0], 'rows' => []];

        $subs = Subscription::whereIn('status', ['active', 'trialing', 'past_due', 'suspended'])->where('is_current', 1)->orderBy('id')->get();

        foreach ($subs as $sub) {
            if ($sub->hasReliableContractedPrice()) {
                $report['counts']['reliable']++;

                continue;
            }
            $e = ContractedPriceEvidence::evaluate($sub);
            $class = $e['proven'] ? 'proven' : (in_array($e['reason'], self::CONTRADICTED, true) ? 'contradicted' : 'indeterminable');
            $report['counts'][$class]++;

            $promoted = $class === 'proven' && $apply && ContractedPriceEvidence::promote($sub, 'billing:reconcile-contracted-prices');
            if ($promoted) {
                $report['counts']['promoted']++;
            }

            $report['rows'][] = [
                'subscription_id' => $sub->id,
                'company_id' => $sub->company_id,
                'plan_key' => $sub->plan_key,
                'interval' => $sub->interval,
                'status' => $sub->status,
                'cents' => $e['cents'],
                'source' => $sub->plan_price_source,
                'class' => $class,
                'reason' => $e['reason'],
                'proposed_source' => $e['proven'] ? ($e['source'] ?? 'reconstructed') : null,
                'evidence_invoice_ids' => $e['invoice_ids'],
                'catalog_at_subscription_cents' => ContractedPriceEvidence::catalogPriceAtSubscription($sub),
                'promoted' => $promoted,
            ];
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($report['rows']) {
            $this->table(['sub', 'company', 'plan', 'interval', 'status', 'cents', 'source', 'class', 'reason', 'catalogue J', 'promoted'], array_map(fn ($r) => [
                $r['subscription_id'], $r['company_id'], $r['plan_key'], $r['interval'], $r['status'], $r['cents'] ?? '—', $r['source'] ?? '—',
                $r['class'], $r['reason'], $r['catalog_at_subscription_cents'] ?? '—', $r['promoted'] ? 'yes' : '',
            ], $report['rows']));
        }
        $c = $report['counts'];
        $this->info(sprintf('[%s] reliable=%d proven=%d promoted=%d contradicted=%d indeterminable=%d',
            strtoupper($report['mode']), $c['reliable'], $c['proven'], $c['promoted'], $c['contradicted'], $c['indeterminable']));
        if (! $apply && $c['proven'] > 0) {
            $this->comment('Proven provenances are promoted with --apply (amounts never change, each promotion is audited).');
        }
        if ($c['contradicted'] + $c['indeterminable'] > 0) {
            $this->comment('Contradicted and indeterminable contracts stay in tariff review : grouped confirmation in Platform (pricing governance).');
        }

        return self::SUCCESS;
    }
}
