<?php

namespace App\Core\Billing;

use App\Core\Models\Company;

/**
 * ADR-962.51 (F2e) — what an immediate settlement would charge : the company's open and overdue invoices with an
 * amount due, oldest first, and their total. Shown to the customer BEFORE consent ; re-computed by the server to
 * refuse a charge that would differ from what was announced.
 */
final class OutstandingSettlement
{
    /** @return array{total_cents:int, currency:string, invoices:list<array{id:int,number:?string,status:string,amount_due_cents:int}>} */
    public static function forCompany(Company $company): array
    {
        $invoices = Invoice::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereIn('status', ['open', 'overdue'])->where('amount_due', '>', 0)
            ->orderBy('due_at')->orderBy('id')->get(['id', 'number', 'status', 'amount_due', 'currency']);

        return [
            'total_cents' => (int) $invoices->sum('amount_due'),
            'currency' => $invoices->first()?->currency ?? ($company->market?->currency ?? 'EUR'),
            'invoices' => $invoices->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'status' => $i->status, 'amount_due_cents' => (int) $i->amount_due])->values()->all(),
        ];
    }
}
