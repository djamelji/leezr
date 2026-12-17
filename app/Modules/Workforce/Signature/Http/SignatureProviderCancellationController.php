<?php

namespace App\Modules\Workforce\Signature\Http;

use App\Http\Controllers\Controller;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use App\Modules\Workforce\Signature\ReadModels\SignatureReadModel;
use App\Modules\Workforce\Signature\Services\SignatureProviderCancellation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DOC-SIGN-01 — recovery of a cancellation the provider has not confirmed (pending or failed) : one more attempt now,
 * by a person holding workforce_signature.manage, within the perimeter of the signature list. The answer is the real
 * resulting state (confirmed only when the provider confirmed it).
 */
class SignatureProviderCancellationController extends Controller
{
    public function retry(Request $request, int $id): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $req = SignatureReadModel::scopedQuery($request, $companyId)->where('id', $id)->firstOrFail();
        if ($req->status !== SignatureRequest::STATUS_CANCELLED || ! in_array(SignatureProviderCancellation::state($req), ['pending', 'failed'], true)) {
            return response()->json(['message' => __('Nothing to propagate to the provider.'), 'errors' => ['status' => ['nothing_to_propagate']]], 422);
        }
        app(SignatureProviderCancellation::class)->attempt($companyId, (int) $req->id, force: true);

        return response()->json(SignatureReadModel::present(SignatureRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $req->id)->with(['signers', 'document.template'])->firstOrFail()));
    }
}
