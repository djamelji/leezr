<?php

namespace App\Core\Rules;

/**
 * C1 (ADR-907) — the life of a rule version : DRAFT (a proposal, applied to nobody) → TO_REVIEW (published by a second
 * operator, four eyes) → VALIDATED (legal review by a DESIGNATED reviewer, never simulated, never self-reviewed).
 *
 * Application : a published Market version applies (to_review or validated) and its status is always shown — this keeps
 * the historical behaviour (ADR-897 publication) and the 12 historical French rules unchanged, flagged « to review ».
 * A CONVENTION rule applies only once validated (no unvalidated conventional rule is activated silently).
 *
 * A validation is bound to the value it reviewed : if the value of the row later changes (code alignment, SystemSync),
 * the effective status is « to_review » again.
 */
final class RuleReviewStatus
{
    public const DRAFT = 'draft';
    public const TO_REVIEW = 'to_review';
    public const VALIDATED = 'validated';

    public static function effective(?string $status, mixed $value, mixed $reviewedValue): string
    {
        if ($status !== self::VALIDATED) {
            return $status ?: self::TO_REVIEW;
        }

        return self::canon($value) === self::canon($reviewedValue) ? self::VALIDATED : self::TO_REVIEW;
    }

    private static function canon(mixed $v): string
    {
        if (is_array($v)) {
            ksort($v);
            $v = array_map(fn ($x) => is_array($x) ? json_decode(self::canon($x), true) : $x, $v);
        }

        return json_encode($v);
    }
}
