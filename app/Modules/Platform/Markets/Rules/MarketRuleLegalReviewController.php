<?php

namespace App\Modules\Platform\Markets\Rules;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** C1 (ADR-907, D39) — legal review by a designated reviewer (see RuleLegalReviewService). */
class MarketRuleLegalReviewController
{
    public function __construct(private readonly RuleLegalReviewService $reviews) {}

    public static function designatedCount(): int
    {
        return RuleLegalReviewService::designatedCount();
    }

    public function reviewMarketRule(Request $request, string $marketKey, int $versionId): JsonResponse
    {
        return response()->json(['id' => $versionId, 'review_status' => $this->reviews->reviewMarketRule($request->user('platform'), $marketKey, $versionId, $this->input($request))]);
    }

    public function reviewConventionRule(Request $request, int $conventionId, int $ruleId): JsonResponse
    {
        return response()->json(['id' => $ruleId, 'review_status' => $this->reviews->reviewConventionRule($request->user('platform'), $conventionId, $ruleId, $this->input($request))]);
    }

    public function conventions(Request $request): JsonResponse
    {
        return response()->json($this->reviews->conventions($request->user('platform')));
    }

    private function input(Request $request): array
    {
        return $request->validate(['decision' => 'required|in:validated,changes_requested', 'note' => 'required|string|min:10|max:500']);
    }
}
