<?php

namespace App\Modules\Core\Billing\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/** P1a — the company's invoices and subscriptions (amounts in the invoice currency). Platform-internal billing is never exported. */
final class BillingExtract implements DataExtractProvider
{
    // P1c-4 (ADR-966.30) — schema 2 : invoice_id / subscription_id appended (last column) : the keys billing/*_details.csv refer to
    private const INVOICE_COLUMNS = ['number', 'status', 'issued_at', 'due_at', 'paid_at', 'period_start', 'period_end', 'subtotal', 'tax_amount', 'amount', 'amount_due', 'currency', 'invoice_id'];

    private const SUBSCRIPTION_COLUMNS = ['plan', 'interval', 'status', 'contracted_price', 'period_start', 'period_end', 'cancel_at_period_end', 'created_at', 'subscription_id'];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.billing:billing', scope: 'company', order: 70, format: 'csv', paths: ['billing/invoices.csv', 'billing/subscriptions.csv'],
            columns: array_values(array_unique(array_merge(self::INVOICE_COLUMNS, self::SUBSCRIPTION_COLUMNS))), sensitivity: 'standard', tables: ['invoices', 'subscriptions'], permission: 'billing.manage', // ADR-982 (O1) : every billing screen
            temporal: 'issued_at', schemaVersion: 2,
            sourceColumns: [
                'invoices' => ['id', 'company_id', 'number', 'status', 'issued_at', 'due_at', 'paid_at', 'period_start', 'period_end', 'subtotal', 'tax_amount', 'amount', 'amount_due', 'currency'],
                'subscriptions' => ['id', 'company_id', 'plan_key', 'interval', 'status', 'plan_price_cents', 'current_period_start', 'current_period_end', 'cancel_at_period_end', 'created_at'],
            ],
            excludedColumns: [
                'invoices' => array_fill_keys(['billing_model_version', 'annexe_suffix', 'subscription_id', 'renewal_key', 'parent_invoice_id', 'tax_rate_bps', 'tax_exemption_reason', 'coupon_id',
                    'wallet_credit_applied', 'billing_snapshot', 'provider', 'provider_invoice_id', 'retry_count', 'next_retry_at', 'finalized_at', 'voided_at', 'notes', 'metadata', 'created_at', 'updated_at'],
                    'decided by core.billing:billing_details (billing/invoice_details.csv)'),
                'subscriptions' => array_fill_keys(['plan_price_source', 'v2_effective_at', 'commercial_policy_version', 'provider', 'provider_subscription_id', 'trial_ends_at', 'billing_anchor_day',
                    'is_current', 'metadata', 'coupon_id', 'coupon_months_remaining', 'updated_at'], 'decided by core.billing:billing_details (billing/subscription_details.csv)'),
            ],
            // P1c-3 (ADR-966.27) — amounts formatted from integer cents (never a float) ; dates are the calendar day of the recorded instant
            columnTypes: ['number' => 'identifier?', 'status' => 'code', 'subscriptions.csv#status' => 'enum:'.implode('|', \App\Core\Billing\Subscription::STATES),
                'issued_at,due_at,paid_at,period_start,period_end,created_at' => 'date?',
                'subtotal,tax_amount,amount,amount_due' => 'decimal_comma', 'contracted_price' => 'decimal_comma?', 'currency' => 'currency',
                'plan,interval' => 'code', 'cancel_at_period_end' => 'boolean', 'invoice_id,subscription_id' => 'integer'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink)), ...BillingDetailsExtract::datasets()];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $money = fn ($cents) => $cents === null ? '' : number_format($cents / 100, 2, ',', '');
        $sink->csv('billing/invoices.csv', 'invoices', self::INVOICE_COLUMNS, (function () use ($company, $money) {
            foreach (DB::table('invoices')->where('company_id', $company->id)->orderBy('issued_at')->cursor() as $i) {
                yield ['number' => $i->number, 'status' => $i->status, 'issued_at' => substr((string) $i->issued_at, 0, 10), 'due_at' => substr((string) $i->due_at, 0, 10),
                    'paid_at' => substr((string) $i->paid_at, 0, 10), 'period_start' => substr((string) $i->period_start, 0, 10), 'period_end' => substr((string) $i->period_end, 0, 10),
                    'subtotal' => $money($i->subtotal), 'tax_amount' => $money($i->tax_amount), 'amount' => $money($i->amount), 'amount_due' => $money($i->amount_due), 'currency' => $i->currency, 'invoice_id' => $i->id];
            }
        })());
        $sink->csv('billing/subscriptions.csv', 'subscriptions', self::SUBSCRIPTION_COLUMNS, (function () use ($company, $money) {
            foreach (DB::table('subscriptions')->where('company_id', $company->id)->orderBy('created_at')->cursor() as $s) {
                yield ['plan' => $s->plan_key, 'interval' => $s->interval, 'status' => $s->status, 'contracted_price' => $money($s->plan_price_cents),
                    'period_start' => substr((string) $s->current_period_start, 0, 10), 'period_end' => substr((string) $s->current_period_end, 0, 10),
                    'cancel_at_period_end' => $s->cancel_at_period_end ? 'yes' : 'no', 'created_at' => substr((string) $s->created_at, 0, 10), 'subscription_id' => $s->id];
            }
        })());
    }
}
