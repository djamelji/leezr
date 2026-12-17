<?php

namespace App\Core\Modules\Pricing;

/**
 * BILL-SEAT-01 — the monthly price of a module for a company, in THREE distinct states (DECISIONS « Règle de calcul ») :
 *
 *   priced        determined, > 0
 *   zero          determined, legitimately 0 (e.g. head-count within the included units) : the add-on is still recorded
 *   undetermined  cannot be computed (unsupported model, parameters missing for the plan, metric unregistered or failed,
 *                 no company to count) : NEVER read as free — monthlyCents is null
 *
 * Per-seat fields (quantity, included, unitCents, metric, at) are set for a per_seat price : the contractual snapshot.
 */
final class ModulePrice
{
    public const PRICED = 'priced';

    public const ZERO = 'zero';

    public const UNDETERMINED = 'undetermined';

    private function __construct(
        public readonly string $status,
        public readonly string $model,
        public readonly ?int $monthlyCents,
        public readonly ?string $reason = null,
        public readonly ?string $metric = null,
        public readonly ?int $quantity = null,
        public readonly ?int $included = null,
        public readonly ?int $unitCents = null,
        public readonly ?string $at = null,
    ) {}

    public static function fixed(string $model, int $monthlyCents): self
    {
        return new self($monthlyCents > 0 ? self::PRICED : self::ZERO, $model, max(0, $monthlyCents));
    }

    public static function perSeat(string $metric, int $quantity, int $included, int $unitCents, string $at): self
    {
        $monthly = max(0, $quantity - $included) * $unitCents;

        return new self($monthly > 0 ? self::PRICED : self::ZERO, 'per_seat', $monthly, null, $metric, $quantity, $included, $unitCents, $at);
    }

    public static function undetermined(string $model, string $reason, ?string $metric = null): self
    {
        return new self(self::UNDETERMINED, $model, null, $reason, $metric);
    }

    public function isDetermined(): bool
    {
        return $this->status !== self::UNDETERMINED;
    }

    public function isPerSeat(): bool
    {
        return $this->model === 'per_seat';
    }

    /** seats billed above the included units */
    public function billableSeats(): int
    {
        return $this->isPerSeat() && $this->quantity !== null ? max(0, $this->quantity - (int) $this->included) : 0;
    }

    /** the monthly amount, or the refusal : an undetermined price is never 0 */
    public function monthlyOrFail(string $moduleKey): int
    {
        if (! $this->isDetermined()) {
            throw new UndeterminedPriceException($moduleKey, (string) $this->reason);
        }

        return (int) $this->monthlyCents;
    }

    /** @return array{counted: int, included: int, unit_cents: int}|null the per-seat terms a customer consents to */
    public function seatTerms(): ?array
    {
        return $this->isPerSeat() && $this->isDetermined()
            ? ['counted' => (int) $this->quantity, 'included' => (int) $this->included, 'unit_cents' => (int) $this->unitCents]
            : null;
    }
}
