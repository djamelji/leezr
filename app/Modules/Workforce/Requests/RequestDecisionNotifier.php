<?php

namespace App\Modules\Workforce\Requests;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Workforce\Employee;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ADR-895 (Lot 5) — the employee RECEIVES the decision on what he asked : a leave, a day declaration, a timesheet.
 * One topic (`workforce.request_decided`), sent after the decision is committed, to the person's account only (an
 * employee without an account sees it in his file). A notification failure never blocks the decision (reported).
 */
final class RequestDecisionNotifier
{
    /** @param  'leave'|'day'|'timesheet'  $kind */
    public static function afterCommit(int $companyId, int $employeeId, string $kind, bool $approved, ?string $reason, array $what, string $entity): void
    {
        DB::afterCommit(function () use ($companyId, $employeeId, $kind, $approved, $reason, $what, $entity) {
            try {
                $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $employeeId)->first();
                $user = $employee?->user_id ? User::find($employee->user_id) : null;
                $company = Company::find($companyId);
                if (! $user || ! $company) {
                    return;
                }
                // rendered in the RECIPIENT's language (as the notification itself) : dates and words alike
                $loc = $user->locale ?: 'fr';
                foreach (['from', 'to', 'date'] as $k) {
                    if (! empty($what[$k])) {
                        $what[$k] = \Carbon\Carbon::parse($what[$k])->locale($loc)->isoFormat('D MMM YYYY');
                    }
                }
                $params = [
                    'what' => __("requests_decided.what.{$kind}", $what, $loc),
                    'outcome' => __('requests_decided.'.($approved ? 'approved' : 'rejected'), [], $loc),
                    'reason' => $reason ? __('requests_decided.reason', ['reason' => $reason], $loc) : '',
                    'link' => '/company/workforce/me',
                ];
                NotificationDispatcher::send('workforce.request_decided', collect([$user]), $params, $company, null, $entity.':'.($approved ? 'approved' : 'rejected'));
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /** Calendar day as 'Y-m-d' (formatted later in the recipient's language). */
    public static function day(?CarbonInterface $d): string
    {
        return $d ? $d->toDateString() : '';
    }
}
