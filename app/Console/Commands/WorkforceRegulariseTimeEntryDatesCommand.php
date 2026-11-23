<?php

namespace App\Console\Commands;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-893.1 — reversible regularisation of the `date` of historical punches recorded on the UTC day instead of the LOCAL
 * day of the company (punches between local midnight and the UTC offset, before ADR-893).
 *
 *  - default = dry run : lists every punch whose stored day differs from its local day, with the timesheet periods involved
 *  - --apply --ids=… : writes a backup file FIRST, then updates only the listed punches in one transaction, one audit entry
 *    each ; a punch inside an approved / locked timesheet period is refused (it must be reopened through the timesheet
 *    workflow first)
 *  - --revert=<backup file> : restores the previous dates (only where the date is still the regularised one)
 * Never run on a real base without an explicit decision ; it never touches clock_in / clock_out / durations.
 */
class WorkforceRegulariseTimeEntryDatesCommand extends Command
{
    protected $signature = 'workforce:regularise-time-entry-dates
        {--company= : company id (required)}
        {--ids= : comma separated punch ids to regularise (with --apply)}
        {--apply : write (otherwise dry run)}
        {--revert= : backup file to restore}';

    protected $description = 'Dry-run / apply / revert the local-day regularisation of historical punches (ADR-893.1)';

    public function handle(): int
    {
        $companyId = (int) $this->option('company');
        if ($companyId <= 0) {
            $this->error('--company is required.');

            return self::FAILURE;
        }
        if ($file = $this->option('revert')) {
            return $this->revert($companyId, (string) $file);
        }

        $zone = ShiftTime::companyZone($companyId);
        $rows = $this->candidates($companyId, $zone);
        $this->table(['id', 'employee', 'status', 'clock_in (UTC)', 'stored day', 'local day', 'blocking periods'], $rows->map(fn ($r) => [
            $r['id'], $r['employee_id'], $r['status'], $r['clock_in_utc'], $r['stored_date'], $r['local_date'], implode(', ', $r['blocking']) ?: '—',
        ])->all());
        if (! $this->option('apply')) {
            $this->info("Dry run ({$zone}) : {$rows->count()} punch(es). Nothing written.");

            return self::SUCCESS;
        }

        $ids = array_filter(array_map('intval', explode(',', (string) $this->option('ids'))));
        $selected = $rows->whereIn('id', $ids);
        if (! $ids || $selected->count() !== count($ids)) {
            $this->error('--apply needs --ids= listing only punches shown by the dry run.');

            return self::FAILURE;
        }
        if ($blocked = $selected->filter(fn ($r) => $r['blocking'])->pluck('id')->all()) {
            $this->error('Refused : punch(es) '.implode(', ', $blocked).' belong to an approved / locked timesheet period.');

            return self::FAILURE;
        }

        $backup = 'regularisations/time-entry-dates-'.$companyId.'-'.now()->format('Ymd-His').'.json';
        Storage::put($backup, json_encode(['company_id' => $companyId, 'zone' => $zone, 'at' => now()->toIso8601String(),
            'rows' => $selected->map(fn ($r) => ['id' => $r['id'], 'from' => $r['stored_date'], 'to' => $r['local_date']])->values()->all()], JSON_PRETTY_PRINT));

        DB::transaction(function () use ($selected, $companyId) {
            foreach ($selected as $r) {
                TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $r['id'])->update(['date' => $r['local_date']]);
                app(AuditLogger::class)->logCompany($companyId, 'time_entry.date_regularised', 'time_entry', (string) $r['id'], [
                    'actorType' => 'system', 'diffBefore' => ['date' => $r['stored_date']], 'diffAfter' => ['date' => $r['local_date']],
                ]);
            }
        });
        $this->info("Applied to {$selected->count()} punch(es). Backup : ".Storage::path($backup));

        return self::SUCCESS;
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> */
    private function candidates(int $companyId, string $zone)
    {
        return TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->whereNotNull('clock_in')->orderBy('id')->get()
            ->map(function (TimeEntry $e) use ($companyId, $zone) {
                $local = ShiftTime::localDate($e->clock_in, $zone);
                $stored = $e->date->toDateString();
                if ($local === $stored) {
                    return null;
                }
                [$lo, $hi] = $local < $stored ? [$local, $stored] : [$stored, $local];
                $blocking = TimesheetPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $e->employee_id)
                    ->whereIn('status', [TimesheetPeriod::STATUS_APPROVED, TimesheetPeriod::STATUS_LOCKED])
                    ->whereDate('period_start', '<=', $hi)->whereDate('period_end', '>=', $lo)->pluck('id')->all();

                return ['id' => $e->id, 'employee_id' => $e->employee_id, 'status' => $e->status, 'clock_in_utc' => $e->clock_in->toIso8601String(),
                    'stored_date' => $stored, 'local_date' => $local, 'blocking' => $blocking];
            })->filter()->values();
    }

    private function revert(int $companyId, string $file): int
    {
        $root = rtrim(Storage::path(''), '/').'/';
        $path = str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
        if (! Storage::exists($path)) {
            $this->error("Backup not found : {$file}");

            return self::FAILURE;
        }
        $data = json_decode(Storage::get($path), true);
        if ((int) ($data['company_id'] ?? 0) !== $companyId) {
            $this->error('This backup belongs to another company.');

            return self::FAILURE;
        }
        $restored = 0;
        DB::transaction(function () use ($data, $companyId, &$restored) {
            foreach ($data['rows'] ?? [] as $r) {
                $n = TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $r['id'])->whereDate('date', $r['to'])->update(['date' => $r['from']]);
                if ($n) {
                    $restored++;
                    app(AuditLogger::class)->logCompany($companyId, 'time_entry.date_regularisation_reverted', 'time_entry', (string) $r['id'], [
                        'actorType' => 'system', 'diffBefore' => ['date' => $r['to']], 'diffAfter' => ['date' => $r['from']],
                    ]);
                }
            }
        });
        $this->info("Restored {$restored} punch(es) from {$file}.");

        return self::SUCCESS;
    }
}
