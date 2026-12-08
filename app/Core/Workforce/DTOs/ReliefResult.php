<?php

namespace App\Core\Workforce\DTOs;

/**
 * Stub DTO for employer contribution reliefs (allègements de cotisations).
 *
 * Phase 5.2: Structure only — no actual RGDU computation.
 * The RGDU (Réduction Générale Dégressive Unifiée, ex-Fillon) formula
 * will be implemented in a future phase when all parameters are available.
 *
 * Each relief line represents one exoneration/reduction:
 *   - code: 'rgdu', 'exoneration_hs', 'zfu', etc.
 *   - label: human-readable name
 *   - employer_relief_cents: amount of employer contribution reduction
 */
readonly class ReliefResult
{
    /**
     * @param  int  $totalEmployerReliefCents  Total employer contribution reduction (in cents)
     * @param  array  $lines  Array of relief line arrays [{code, label, employer_relief_cents}]
     */
    public function __construct(
        public int $totalEmployerReliefCents,
        public array $lines,
        public ?array $notComputable = null, // ADR-954.9 — {code, reason, …} : the relief could not be computed reliably (never a guessed amount)
    ) {}

    public function toArray(): array
    {
        // ADR-954.9 — a relief that could not be computed has NO amount (null), never a 0 that reads as « computed at 0 € »
        return [
            'total_employer_relief_cents' => $this->notComputable ? null : $this->totalEmployerReliefCents,
            'lines' => $this->lines,
        ] + ($this->notComputable ? ['status' => 'not_computable', 'not_computable' => [$this->notComputable]] : []);
    }

    /**
     * Create an empty stub (no reliefs applied).
     */
    public static function stub(): self
    {
        return new self(
            totalEmployerReliefCents: 0,
            lines: [],
        );
    }
}
