<?php

namespace App\Modules\Platform\Companies\Http;

use App\Core\Models\Company;
use App\Core\Storage\StorageSupervisionReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/** ADR-963 addendum 3 — storage supervision (read-only ; volumes and counts, never a path or a document). */
class CompanyStorageController extends Controller
{
    public function show(int $id): JsonResponse
    {
        return response()->json(StorageSupervisionReadModel::forCompany(Company::query()->findOrFail($id)));
    }

    public function overview(): JsonResponse
    {
        return response()->json(StorageSupervisionReadModel::overview());
    }
}
