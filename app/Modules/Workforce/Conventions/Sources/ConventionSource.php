<?php

namespace App\Modules\Workforce\Conventions\Sources;

/**
 * ADR-915 — an official source of conventions. It returns NORMALIZED records ; it never decides what is legally valid.
 *
 * Record : [
 *   'idcc' => string, 'title' => string, 'short_name' => ?string, 'source_ref' => string, 'source_url' => ?string,
 *   'activity_criteria' => ?['codes' => list<string>, 'reference' => string]   // only when the source publishes them
 *   'versions' => list<['kind' => 'base'|'amendment', 'label' => string, 'source_ref' => string, 'source_url' => ?string,
 *                       'effective_from' => ?Y-m-d, 'effective_until' => ?Y-m-d, 'published_on' => ?Y-m-d]>,
 *   'provisions' => list<['domain' => string, 'rule_type' => string, 'rule_key' => string, 'value' => array,
 *                         'population' => ?array, 'effective_from' => Y-m-d, 'effective_until' => ?Y-m-d,
 *                         'reference' => string, 'annex' => ?string, 'override_mode' => ?string]>  // structured values only
 * ]
 */
interface ConventionSource
{
    public function name(): string;

    /** @return array{ok: bool, reason: ?string} — a source that cannot be trusted or reached refuses, it never guesses */
    public function available(): array;

    /** @return iterable<array<string, mixed>> */
    public function fetch(string $marketKey, array $knownIdcc = []): iterable;
}
