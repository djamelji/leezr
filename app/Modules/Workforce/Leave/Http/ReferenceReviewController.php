<?php

namespace App\Modules\Workforce\Leave\Http;

use App\Core\Models\Company;
use App\Modules\Workforce\Leave\ReferenceCatalogReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-962.73 — the changes of the validated Market absence catalog, read (pure) and decided one by one. */
class ReferenceReviewController
{
    public function index(Request $request, ReferenceCatalogReview $review): JsonResponse
    {
        return response()->json(['rows' => $review->rows($this->company($request))]);
    }

    public function decide(Request $request, string $code, ReferenceCatalogReview $review): JsonResponse
    {
        $data = $request->validate(['version_id' => 'required|integer', 'decision' => 'required|in:adopt,keep']);
        try {
            $row = $review->decide($this->company($request), $code, (int) $data['version_id'], $data['decision'], (int) $request->user()->id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['decided' => $row, 'rows' => $review->rows($this->company($request))]);
    }

    private function company(Request $request): Company
    {
        return Company::withoutGlobalScopes()->findOrFail((int) $request->attributes->get('company_id'));
    }
}
