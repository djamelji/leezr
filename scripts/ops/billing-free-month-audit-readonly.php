<?php

/**
 * ADR-964.5 — READ-ONLY audit of the « free month » renewal defect (fixed on dev, commit 6bd474a5).
 *
 * Before the fix, billing:renew took ANY non-void invoice of the subscription with the new period's dates for « the
 * renewal already exists » : a module activation invoiced between the period end and the renewal run made the period
 * advance WITHOUT billing the plan. This script lists the periods where that may have happened : a non-void invoice of
 * a subscription made of module lines only, with no plan invoice of the same subscription starting the same day, while
 * the subscription's plan has a price.
 *
 * It writes NOTHING (SELECT only) and prints identifiers and amounts only (no name, e-mail or address).
 * Usage (from the application root) : php scripts/ops/billing-free-month-audit-readonly.php
 * Never invoice or charge anything from its output without the owner's decision.
 */

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$rows = DB::select(<<<'SQL'
    SELECT i.id AS invoice_id, i.number, i.company_id, i.subscription_id, DATE(i.period_start) AS period_start,
           DATE(i.period_end) AS period_end, i.status, i.amount, s.plan_key, s.interval AS sub_interval
    FROM invoices i
    JOIN subscriptions s ON s.id = i.subscription_id
    JOIN plans p ON p.key = s.plan_key
    WHERE i.status NOT IN ('void', 'draft')
      AND i.finalized_at IS NOT NULL
      AND i.parent_invoice_id IS NULL
      AND (p.price_monthly > 0 OR p.price_yearly > 0)
      -- the defect's shape : an invoice made of MODULE lines only (an activation), standing alone for that period
      AND EXISTS (SELECT 1 FROM invoice_lines l WHERE l.invoice_id = i.id AND l.type = 'addon')
      AND NOT EXISTS (SELECT 1 FROM invoice_lines l WHERE l.invoice_id = i.id AND l.type <> 'addon')
      AND NOT EXISTS (
          SELECT 1 FROM invoices j JOIN invoice_lines lj ON lj.invoice_id = j.id AND lj.type = 'plan'
          WHERE j.subscription_id = i.subscription_id AND j.status NOT IN ('void', 'draft')
            AND DATE(j.period_start) = DATE(i.period_start)
      )
      -- a FULL period from that day (what alignedPeriod bills when the old period has just ended) ; an activation in
      -- the middle of a period is prorated to the period end, shorter, and never matches
      AND DATE(i.period_end) = DATE(CASE WHEN s.interval = 'yearly' THEN DATE_ADD(i.period_start, INTERVAL 1 YEAR)
                                         ELSE DATE_ADD(i.period_start, INTERVAL 1 MONTH) END)
    ORDER BY i.company_id, i.period_start
SQL);

$env = config('app.env');
$db = config('database.connections.'.config('database.default').'.database');
fwrite(STDOUT, "env={$env} database={$db} candidates=".count($rows).PHP_EOL);
foreach ($rows as $r) {
    fwrite(STDOUT, sprintf('company #%d sub #%d %s %s→%s invoice %s (#%d, %s, %.2f) — no plan invoice for this period%s',
        $r->company_id, $r->subscription_id, $r->plan_key.'/'.$r->sub_interval, $r->period_start, $r->period_end,
        $r->number, $r->invoice_id, $r->status, $r->amount / 100, PHP_EOL));
}
fwrite(STDOUT, 'A candidate is a period to REVIEW (a trial, a free period or a Platform decision can explain it) : nothing is billed by this script.'.PHP_EOL);
