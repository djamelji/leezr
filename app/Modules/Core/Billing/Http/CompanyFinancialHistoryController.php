<?php

namespace App\Modules\Core\Billing\Http;

use App\Core\Billing\ReadModels\CompanyFinancialHistoryReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-962.95 — GET /billing/history (list) and GET /billing/history/{type}/{id} (one operation + what is linked to it).
 * Company-safe projection, company-scoped ; same guard as the rest of billing (core.billing + billing.manage).
 */
class CompanyFinancialHistoryController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['nullable', 'in:payment,credit_note,wallet,refund'],
            'status' => ['nullable', 'string', 'in:succeeded,pending,processing,failed,refunded,issued,applied,credit,debit,requested,canceled,reversed'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(CompanyFinancialHistoryReadService::page(
            $request->attributes->get('company'),
            array_intersect_key($data, array_flip(['type', 'status', 'from', 'to'])),
            (int) ($data['page'] ?? 1),
            (int) ($data['per_page'] ?? 20),
        ));
    }

    public function show(Request $request, string $type, int $id): JsonResponse
    {
        $detail = in_array($type, CompanyFinancialHistoryReadService::TYPES, true)
            ? CompanyFinancialHistoryReadService::detail($request->attributes->get('company'), $type, $id)
            : null;

        return $detail ? response()->json($detail) : response()->json(['message' => 'Not found.'], 404);
    }
}
