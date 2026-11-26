<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Workforce\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** C5 (ADR-909, B) — PREVIEW of a period closing (never applied from here) : consequences per person and the legal gate. */
class LeaveClosingController
{
    public function preview(Request $request, LeavePeriodClosingService $svc): JsonResponse
    {
        $year = (int) $request->validate(['year' => 'required|integer|min:2000|max:2100'])['year'];
        $r = $svc->close((int) $request->attributes->get('company_id'), $year, false);
        $names = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))
            ->whereIn('id', collect($r['rows'])->pluck('employee_id')->merge(collect($r['blocked'])->pluck('employee_id')))->get()->mapWithKeys(fn ($e) => [$e->id => trim($e->first_name.' '.$e->last_name)]);
        $name = fn ($row) => $row + ['name' => $names[$row['employee_id']] ?? null];

        // G.1 — while the rules are not validated, every figure is a HYPOTHESIS (company cap + calendar-year keys) : said
        return response()->json(['year' => $year, 'hypothetical' => $r['gate']['status'] !== 'applicable', 'balances_modified' => false, 'gate' => $r['gate'] + ['labels' => array_map(fn ($x) => __("leave.closing_reason.{$x}"), $r['gate']['reasons'])],
            'rows' => array_map($name, $r['rows']), 'blocked' => array_map($name, $r['blocked']), 'skipped_types' => $r['skipped_types']]);
    }
}
