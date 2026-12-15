<?php

namespace App\Core\Billing\DTOs;

/**
 * Complete price breakdown: lines + subtotal + tax + total.
 *
 * Used by:
 *   - Preview endpoints → toArray() → JSON response
 *   - InvoiceIssuer → toInvoiceLines() → addLine() calls
 */
readonly class PriceBreakdown
{
    public int $subtotal;
    public int $taxAmount;
    public int $total;

    /**
     * @param  PriceLine[]  $lines
     */
    public function __construct(
        public array $lines,
        public int $taxRateBps,
        public ?string $taxExemptionReason,
        public string $currency,
        public ?CouponInfo $coupon = null,
    ) {
        $this->subtotal = array_sum(array_map(fn (PriceLine $l) => $l->amount, $this->lines));
        $this->taxAmount = \App\Core\Billing\TaxResolver::compute($this->subtotal, $this->taxRateBps);
        $taxMode = \App\Core\Billing\PlatformBillingPolicy::instance()->tax_mode;
        $this->total = $taxMode === 'inclusive'
            ? $this->subtotal
            : $this->subtotal + $this->taxAmount;
    }

    /** Positive lines only (plan + addons). */
    public function positiveLines(): array
    {
        return array_values(array_filter($this->lines, fn (PriceLine $l) => $l->amount > 0));
    }

    /** Discount line (coupon) if present. */
    public function discountLine(): ?PriceLine
    {
        foreach ($this->lines as $line) {
            if ($line->type === 'discount') {
                return $line;
            }
        }

        return null;
    }

    /** Plan line if present. */
    public function planLine(): ?PriceLine
    {
        foreach ($this->lines as $line) {
            if ($line->type === 'plan') {
                return $line;
            }
        }

        return null;
    }

    /** Addon lines. */
    public function addonLines(): array
    {
        return array_values(array_filter($this->lines, fn (PriceLine $l) => $l->type === 'addon'));
    }

    /**
     * Convert to InvoiceIssuer-compatible line arrays.
     *
     * @return array[] Each element has: type, description, unitAmount, quantity, moduleKey, metadata
     */
    public function toInvoiceLines(): array
    {
        return array_map(fn (PriceLine $l) => $l->toArray(), $this->lines);
    }

    public function toArray(): array
    {
        return [
            'lines' => array_map(fn (PriceLine $l) => $l->toArray(), $this->lines),
            'subtotal' => $this->subtotal,
            'tax_rate_bps' => $this->taxRateBps,
            'tax_exemption_reason' => $this->taxExemptionReason,
            'tax_amount' => $this->taxAmount,
            'total' => $this->total,
            'currency' => $this->currency,
            'coupon' => $this->coupon?->toArray(),
        ];
    }

    /**
     * MF-3A — canonical fingerprint of the financial terms this breakdown states : every billed line (type, module,
     * amount, required or chosen), subtotal, tax rate and amount, total, currency and coupon, plus the context the caller
     * adds (plan, billing cycle, Market…). Wording is excluded : the same terms in another language are the same terms.
     * The server recomputes it at acceptance ; a difference means the client accepted other terms.
     */
    public function fingerprint(array $context = []): string
    {
        ksort($context);
        $terms = [
            'context' => $context,
            'lines' => array_map(fn (PriceLine $l) => [$l->type, $l->moduleKey, $l->unitAmount, $l->quantity, (bool) ($l->metadata['required'] ?? false)], $this->lines),
            'subtotal' => $this->subtotal,
            'tax_rate_bps' => $this->taxRateBps,
            'tax_amount' => $this->taxAmount,
            'total' => $this->total,
            'currency' => $this->currency,
            'coupon' => $this->coupon?->code,
        ];

        return hash('sha256', json_encode($terms, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
