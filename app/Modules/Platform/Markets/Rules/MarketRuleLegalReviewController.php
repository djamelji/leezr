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

    /** C2.1 — publish a normalized professional category (data, with its source). */
    public function createCategory(Request $request, \App\Modules\Platform\Markets\Rules\ConventionCategoryService $service): JsonResponse
    {
        $data = $request->validate(['market_key' => 'required|string|max:10|exists:markets,key', 'convention_collective_id' => 'nullable|integer',
            'key' => 'required|string|min:2|max:64', 'label' => 'required|string|min:2|max:160', 'source' => 'required|string|min:3|max:160', 'reference' => 'nullable|string|max:500']);

        return response()->json($service->create($data), 201);
    }

    public function archiveCategory(int $id, \App\Modules\Platform\Markets\Rules\ConventionCategoryService $service): JsonResponse
    {
        return response()->json($service->archive($id));
    }

    private function input(Request $request): array
    {
        // ADR-933 : a validation states that the reviewer read the value in the official source (recorded in the trail)
        return $request->validate(['decision' => 'required|in:validated,changes_requested', 'note' => 'required|string|min:10|max:500',
            'source_checked' => 'exclude_unless:decision,validated|accepted']);
    }
}
