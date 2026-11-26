<?php
// recipe clone only : Sal's Monday back to the former « journée confirmée » (no hours), to replay D
\App\Core\Workforce\DayDeclaration::withoutGlobalScopes()->where('company_id', 1)->where('employee_id', 1237)->whereDate('date', '2026-11-23')
    ->update(['start_time' => null, 'end_time' => null, 'break_minutes' => null, 'worked_minutes' => null, 'counting' => null, 'status' => 'approved']);
echo "ok\n";
