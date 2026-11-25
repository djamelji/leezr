<?php

namespace Tests\Support;

use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollectiveRule;

/**
 * C1 (ADR-907) — these tests exercise HOW an applicable convention rule combines with the Market and the company. Since
 * C1, a convention rule applies only once VALIDATED by a legal reviewer : the fixtures here stand for validated rules
 * (status + the reviewed value), as the data would after a real review. The refusal of unvalidated rules is proven in
 * C1RuleEngineTest. No assertion of these tests is changed.
 */
trait ValidatedConventionRules
{
    protected function conventionRulesAreLegallyValidated(): void
    {
        ConventionCollectiveRule::creating(function (ConventionCollectiveRule $r) {
            if (! $r->review_status) {
                $r->review_status = RuleReviewStatus::VALIDATED;
                $r->reviewed_value = $r->value;
            }
        });
    }
}
