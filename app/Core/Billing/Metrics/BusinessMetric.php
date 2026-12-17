<?php

namespace App\Core\Billing\Metrics;

use App\Core\Models\Company;
use Carbon\CarbonImmutable;

/**
 * BILL-SEAT-01 — a business metric a module price can be computed on (`addon_pricing.pricing_metric`). Declared by the
 * module that owns its canonical source (the Core holds only this contract and the registry, ADR-562).
 *
 * Every metric declares its canonical SOURCE, its DEFINITION, its TENANT SCOPE (always one company : the counter reads
 * only the rows of the company it is given, never through an ambient tenant context) and the meaning of its REFERENCE
 * DATE. A count that cannot be established throws : the registry turns it into « undetermined », never into 0.
 */
interface BusinessMetric
{
    public function key(): string;

    /** what is counted, in plain words (shown on the invoice proof and in the audit) */
    public function definition(): string;

    /** the canonical source (table + rule) */
    public function source(): string;

    /** always 'company' : one company's rows, explicit company_id */
    public function tenantScope(): string;

    /** 'day' : the situation on the given day, bounds included */
    public function referenceDate(): string;

    public function count(Company $company, CarbonImmutable $at): MetricCount;
}
