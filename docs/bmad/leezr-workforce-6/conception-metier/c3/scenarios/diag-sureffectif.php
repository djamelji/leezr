<?php
\App\Core\Tenancy\CompanyContext::runFor(1, function () {
    $m = \App\Modules\Workforce\ReadModels\CoverageReadModel::class;
    $nadia = \App\Core\Workforce\Shift::withoutGlobalScopes()->where('replaces_shift_id', 6669)->value('id');
    foreach (['sans Nadia' => [$nadia], 'avec Nadia' => []] as $label => $ignore) {
        $r = $m::forRange(1, '2026-11-26', '2026-11-26', [], $ignore);
        echo $label, ' : ', json_encode(collect($r['requirements'])->map(fn ($x) => [$x['label'], $x['category_name'], $x['start_time'], $x['end_time'], 'besoin' => $x['headcount'], 'min' => $x['assigned'], 'pic' => $x['peak_assigned'], $x['status'], collect($x['intervals'])->map(fn ($i) => $i['start'].'-'.$i['end'].'='.$i['assigned'])->implode(' ')])), "\n";
    }
    echo 'créneaux publiés du 26 : ', json_encode(\App\Core\Workforce\Shift::withoutGlobalScopes()->where('company_id', 1)->whereDate('date', '2026-11-26')->where('status', 'published')->with('employee:id,first_name,last_name')->get()->map(fn ($s) => [$s->id, $s->employee?->first_name.' '.$s->employee?->last_name, $s->start_at->format('H:i').'-'.$s->end_at->format('H:i'), $s->replaces_shift_id])), "\n";
    echo 'absences approuvées du 26 : ', json_encode(\App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', 1)->whereIn('status', ['approved', 'consumed'])->whereDate('date_from', '<=', '2026-11-26')->whereDate('date_to', '>=', '2026-11-26')->get(['employee_id', 'start_time', 'end_time', 'status'])), "\n";
});
