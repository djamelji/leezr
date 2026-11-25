<?php

namespace App\Modules\Integrations\Universal;

use App\Core\Audit\AuditLogger;
use App\Core\Live\LiveEvents;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationExternalId;
use App\Modules\Integrations\Models\IntegrationInboundEvent;
use App\Modules\Integrations\Models\IntegrationSyncConflict;
use App\Modules\Integrations\Models\IntegrationSyncItem;
use App\Modules\Integrations\Models\IntegrationSyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR-871 — universal connector & generic payroll provider (file-based, no vendor API).
 *
 * 1. Connection: provider from the catalogue (available only), inbound HMAC secret shown once, encrypted at rest.
 * 2. External ids (inbound CSV): PREVIEW first (match order external_id → professional e-mail; a name is never matched
 *    automatically), nothing written; CONFIRM applies creations; a different id already linked on either side opens a
 *    CONFLICT (nothing overwritten); volume guard: changing more than 20 % of existing links needs an explicit flag.
 * 3. Payroll variables (outbound CSV): Leezr is the master; only APPROVED / LOCKED timesheets and approved / consumed
 *    absences of the period; employees without external id are reported, never guessed; idempotent run per
 *    connection × period × template (replaying returns the same run).
 * 4. Inbound events: HMAC-verified, deduplicated by provider event id, recorded and announced on the bus with origin
 *    `connection:{id}` (never sent back to that connection).
 */
final class ConnectorService
{
    public const VOLUME_GUARD = 0.20;

    public function connect(Company $company, User $admin, string $provider, string $label): array
    {
        if (! ProviderCatalog::available($provider)) {
            throw ValidationException::withMessages(['provider_key' => __('integrations.provider_unavailable')]);
        }
        $secret = 'whin_'.Str::random(40);
        $c = IntegrationConnection::query()->create(['company_id' => $company->id, 'provider_key' => $provider, 'label' => trim($label), 'status' => 'active',
            'credentials' => Crypt::encryptString(json_encode(['inbound_secret' => $secret])), 'settings' => ['template' => self::defaultTemplate()], 'created_by' => $admin->id]);
        $this->audit($company->id, 'connection.created', $c->id, ['provider' => $provider]);

        return [$c, $secret];
    }

    // ── external ids ────────────────────────────────────────────────────

    public function previewExternalIds(IntegrationConnection $c, User $actor, string $csv): IntegrationSyncRun
    {
        $rows = $this->parseCsv($csv);
        if (! $rows || ! array_key_exists('external_id', $rows[0])) {
            throw ValidationException::withMessages(['csv' => __('integrations.csv_needs_external_id')]);
        }
        $employees = Employee::query()->where('company_id', $c->company_id)->get(['id', 'email', 'first_name', 'last_name']);
        $byEmail = $employees->filter(fn ($e) => $e->email)->keyBy(fn ($e) => mb_strtolower(trim($e->email)));
        $existing = IntegrationExternalId::query()->where('integration_connection_id', $c->id)->where('resource_type', 'employee')->get();
        $byExt = $existing->keyBy('external_id');
        $byRes = $existing->keyBy('resource_id');
        $plan = [];
        foreach ($rows as $i => $r) {
            $ext = trim((string) ($r['external_id'] ?? ''));
            if ($ext === '') {
                $plan[] = ['line' => $i + 2, 'action' => 'error', 'code' => 'missing_external_id'];
                continue;
            }
            if ($link = $byExt->get($ext)) {
                $plan[] = ['line' => $i + 2, 'action' => 'unchanged', 'external_id' => $ext, 'employee_id' => $link->resource_id];
                continue;
            }
            $email = mb_strtolower(trim((string) ($r['email'] ?? '')));
            $emp = $email !== '' ? $byEmail->get($email) : null;
            if (! $emp) {
                $plan[] = ['line' => $i + 2, 'action' => ($r['last_name'] ?? '') !== '' ? 'propose' : 'not_found', 'external_id' => $ext, 'code' => 'no_automatic_name_match'];
                continue;
            }
            $plan[] = $byRes->has($emp->id)
                ? ['line' => $i + 2, 'action' => 'conflict', 'external_id' => $ext, 'employee_id' => $emp->id, 'current' => $byRes->get($emp->id)->external_id]
                : ['line' => $i + 2, 'action' => 'create', 'external_id' => $ext, 'employee_id' => $emp->id];
        }
        $counts = array_count_values(array_column($plan, 'action'));
        $changes = ($counts['conflict'] ?? 0);
        $guard = $existing->count() > 0 && $changes / max(1, $existing->count()) > self::VOLUME_GUARD;

        return IntegrationSyncRun::query()->create(['company_id' => $c->company_id, 'integration_connection_id' => $c->id, 'flow' => 'employees.external_ids', 'trigger' => 'manual',
            'status' => $guard ? 'awaiting_confirmation' : 'preview', 'counts' => $counts + ['volume_guard' => $guard], 'plan' => $plan, 'started_by' => $actor->id, 'started_at' => now()]);
    }

    public function confirmExternalIds(IntegrationSyncRun $run, User $actor, bool $acknowledgeVolume = false): IntegrationSyncRun
    {
        if (! in_array($run->status, ['preview', 'awaiting_confirmation'], true)) {
            throw ValidationException::withMessages(['run' => __('integrations.run_not_pending')]);
        }
        if ($run->status === 'awaiting_confirmation' && ! $acknowledgeVolume) {
            throw ValidationException::withMessages(['acknowledge_volume' => __('integrations.volume_guard')]);
        }

        return DB::transaction(function () use ($run) {
            $created = 0;
            foreach ($run->plan as $p) {
                if ($p['action'] === 'create') {
                    $taken = IntegrationExternalId::query()->where('integration_connection_id', $run->integration_connection_id)->where('resource_type', 'employee')
                        ->where(fn ($q) => $q->where('external_id', $p['external_id'])->orWhere('resource_id', $p['employee_id']))->lockForUpdate()->exists();
                    if ($taken) { // changed since the preview: never overwrite
                        $this->conflict($run, $p['employee_id'], ['external_id' => $p['external_id'], 'reason' => 'changed_since_preview']);
                        $this->item($run, $p, 'conflict');
                        continue;
                    }
                    IntegrationExternalId::query()->create(['company_id' => $run->company_id, 'integration_connection_id' => $run->integration_connection_id,
                        'resource_type' => 'employee', 'resource_id' => $p['employee_id'], 'external_id' => $p['external_id']]);
                    $created++;
                    $this->item($run, $p, 'ok');
                } elseif ($p['action'] === 'conflict') {
                    $this->conflict($run, $p['employee_id'], ['leezr' => $p['current'], 'external' => $p['external_id']]);
                    $this->item($run, $p, 'conflict');
                } elseif (in_array($p['action'], ['not_found', 'propose', 'error'], true)) {
                    $this->item($run, $p, 'skipped');
                }
            }
            $run->forceFill(['status' => 'succeeded', 'finished_at' => now(), 'counts' => array_merge($run->counts ?? [], ['created' => $created])])->save();
            IntegrationConnection::query()->where('id', $run->integration_connection_id)->update(['last_success_at' => now()]);
            $this->audit($run->company_id, 'external_ids.applied', $run->id, ['created' => $created]);

            return $run;
        });
    }

    public function resolveConflict(IntegrationSyncConflict $conflict, User $actor, string $resolution): IntegrationSyncConflict
    {
        if (! in_array($resolution, ['keep_leezr', 'take_external'], true) || $conflict->status !== 'open') {
            throw ValidationException::withMessages(['resolution' => __('integrations.bad_resolution')]);
        }

        return DB::transaction(function () use ($conflict, $actor, $resolution) {
            if ($resolution === 'take_external' && isset($conflict->diff['external'])) {
                IntegrationExternalId::query()->where('integration_connection_id', $conflict->integration_connection_id)->where('resource_type', $conflict->resource_type)
                    ->where('resource_id', $conflict->resource_id)->update(['external_id' => $conflict->diff['external']]);
            }
            $conflict->forceFill(['status' => 'resolved', 'resolution' => $resolution, 'resolved_by' => $actor->id])->save();
            $this->audit($conflict->company_id, 'conflict.resolved', $conflict->id, ['resolution' => $resolution]);

            return $conflict;
        });
    }

    // ── payroll variables ───────────────────────────────────────────────

    /** @return array{0: IntegrationSyncRun, 1: string} the run and the CSV */
    public function exportPayrollVariables(IntegrationConnection $c, User $actor, string $period): array
    {
        $from = CarbonImmutable::parse($period.'-01')->startOfMonth();
        $to = $from->endOfMonth();
        $template = $c->settings['template'] ?? self::defaultTemplate();
        $key = 'payroll_variables:'.$from->format('Y-m').':'.substr(hash('sha256', json_encode($template)), 0, 12);

        $existing = IntegrationSyncRun::query()->where('integration_connection_id', $c->id)->where('idempotency_key', $key)->first();
        $links = IntegrationExternalId::query()->where('integration_connection_id', $c->id)->where('resource_type', 'employee')->pluck('external_id', 'resource_id');
        $sheets = TimesheetPeriod::query()->where('company_id', $c->company_id)->whereIn('status', [TimesheetPeriod::STATUS_APPROVED, TimesheetPeriod::STATUS_LOCKED])
            ->whereDate('period_start', '>=', $from->toDateString())->whereDate('period_end', '<=', $to->toDateString())->get()->groupBy('employee_id');
        $leaves = LeaveRequest::query()->where('company_id', $c->company_id)->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '<=', $to->toDateString())->whereDate('date_to', '>=', $from->toDateString())->with('leaveType:id,code')->get()->groupBy('employee_id');
        $expenses = \App\Core\Workforce\Expense::query()->where('company_id', $c->company_id)->where('status', 'approved')
            ->whereDate('spent_on', '>=', $from->toDateString())->whereDate('spent_on', '<=', $to->toDateString())->get()->groupBy('employee_id'); // ADR-873
        $employeeIds = collect($sheets->keys())->merge($leaves->keys())->merge($expenses->keys())->unique()->sort()->values();

        $sep = $template['separator'] ?? ';';
        $lines = [implode($sep, array_column($template['columns'], 'header'))];
        $items = [];
        foreach ($employeeIds as $eid) {
            if (! isset($links[$eid])) {
                $items[] = ['ref' => 'employee:'.$eid, 'action' => 'skip', 'status' => 'error', 'code' => 'missing_external_id'];
                continue;
            }
            $s = $sheets->get($eid, collect());
            $values = ['external_id' => $links[$eid], 'period' => $from->format('Y-m'),
                'worked_minutes' => (int) $s->sum('total_worked_minutes'), 'overtime_minutes' => (int) $s->sum('total_overtime_minutes'),
                'absence_days' => round($leaves->get($eid, collect())->sum('days_count_hundredths') / 100, 2),
                'absence_codes' => $leaves->get($eid, collect())->map(fn ($l) => $l->leaveType?->code)->filter()->unique()->implode('|'),
                'expenses' => (int) $expenses->get($eid, collect())->sum('amount_cents')]; // ADR-898 : cents, formatted by the template
            // ADR-905 — presence decisions available to a template (sources), and reported when no column carries them
            $presence = \App\Modules\Workforce\Presence\PresenceTimesheetGuard::summary((int) $c->company_id, (int) $eid, $from->toDateString(), $to->toDateString());
            $values += ['unjustified_absence_days' => $presence['unjustified_absence_days'], 'late_arrivals' => $presence['late_arrivals'], 'late_minutes' => $presence['late_minutes']];
            // P1-8 — measured night / Sunday / public-holiday minutes of the period's timesheet lines, available to a
            // template column (source) ; Leezr computes no majoration and no pay rule from them
            $premium = \App\Core\Workforce\TimesheetLine::query()->whereIn('timesheet_period_id', $s->pluck('id'))->get(['metadata']);
            $values += ['night_minutes' => (int) $premium->sum(fn ($l) => (int) ($l->metadata['night_minutes'] ?? 0)),
                'sunday_minutes' => (int) $premium->sum(fn ($l) => (int) ($l->metadata['sunday_minutes'] ?? 0)),
                'holiday_minutes' => (int) $premium->sum(fn ($l) => (int) ($l->metadata['holiday_minutes'] ?? 0))];
            if ($presence['unjustified_absence_days'] > 0 && ! collect($template['columns'])->contains('source', 'unjustified_absence_days')) {
                $items[] = ['ref' => 'employee:'.$eid, 'action' => 'warn', 'status' => 'warning', 'code' => 'unjustified_absence_without_column'];
            }
            // ADR-898 — `expenses` is now in cents : a template saved before (no transform) still gets a formatted amount
            $specs = fn ($col) => ($col['source'] === 'expenses' && ! collect($col['transforms'] ?? [])->contains('op', 'amount')) ? array_merge($col['transforms'] ?? [], [['op' => 'amount']]) : ($col['transforms'] ?? []);
            $lines[] = implode($sep, array_map(fn ($col) => $this->csvCell(Transforms::apply($values[$col['source']] ?? '', $specs($col), $template['decimal'] ?? ','), $sep), $template['columns']));
            $items[] = ['ref' => 'employee:'.$eid, 'action' => 'create', 'status' => 'ok'];
        }
        $csv = implode("\n", $lines)."\n";
        if ($existing) {
            return [$existing, $csv]; // replay: same run, nothing duplicated
        }

        return DB::transaction(function () use ($c, $actor, $key, $items, $csv) {
            $counts = ['exported' => count(array_filter($items, fn ($i) => $i['status'] === 'ok')), 'missing_external_id' => count(array_filter($items, fn ($i) => $i['status'] === 'error')),
                'presence_warnings' => count(array_filter($items, fn ($i) => $i['status'] === 'warning'))]; // ADR-905
            $run = IntegrationSyncRun::query()->create(['company_id' => $c->company_id, 'integration_connection_id' => $c->id, 'flow' => 'payroll_variables.export', 'trigger' => 'manual',
                'status' => $counts['missing_external_id'] ? 'partial' : 'succeeded', 'idempotency_key' => $key, 'counts' => $counts, 'started_by' => $actor->id, 'started_at' => now(), 'finished_at' => now()]);
            foreach ($items as $i) {
                IntegrationSyncItem::query()->create(['integration_sync_run_id' => $run->id, 'resource_ref' => $i['ref'], 'action' => $i['action'], 'status' => $i['status'], 'error_code' => $i['code'] ?? null]);
            }
            $c->forceFill(['last_success_at' => now()])->save();
            $this->audit($c->company_id, 'payroll_variables.exported', $run->id, $counts + ['bytes' => strlen($csv)]);

            return [$run, $csv];
        });
    }

    // ── inbound ─────────────────────────────────────────────────────────

    /** @return array{0: int, 1: string} HTTP status and outcome */
    public function receive(IntegrationConnection $c, string $body, ?string $signature): array
    {
        $secret = json_decode(Crypt::decryptString((string) $c->credentials), true)['inbound_secret'] ?? null;
        $ok = false;
        if ($secret && $signature && preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', $signature, $m) && abs(time() - (int) $m[1]) <= 300) {
            $ok = hash_equals(hash_hmac('sha256', $m[1].'.'.$body, $secret), $m[2]);
        }
        if (! $ok) {
            return [401, 'bad_signature'];
        }
        if ($c->status !== 'active') {
            return [409, 'connection_'.$c->status];
        }
        $payload = json_decode($body, true) ?: [];
        $eventId = Str::limit((string) ($payload['id'] ?? ''), 120, '');
        if ($eventId === '') {
            return [422, 'missing_event_id'];
        }

        return DB::transaction(function () use ($c, $payload, $eventId) {
            $row = IntegrationInboundEvent::query()->firstOrCreate(['integration_connection_id' => $c->id, 'provider_event_id' => $eventId],
                ['company_id' => $c->company_id, 'type' => Str::limit((string) ($payload['type'] ?? 'unknown'), 60, ''), 'signature_ok' => true, 'received_at' => now()]);
            if (! $row->wasRecentlyCreated) {
                return [200, 'duplicate_ignored'];
            }
            $row->forceFill(['processed_at' => now(), 'outcome' => 'recorded'])->save();
            LiveEvents::as('connection:'.$c->id, fn () => LiveEvents::record($c->company_id, 'integration.inbound', 'integration_connection', $c->id, null, ['permission' => 'integrations.manage'], ['type' => $row->type]));

            return [202, 'recorded'];
        });
    }

    // ── helpers ─────────────────────────────────────────────────────────

    public static function defaultTemplate(): array
    {
        return ['separator' => ';', 'decimal' => ',', 'columns' => [
            ['header' => 'matricule', 'source' => 'external_id', 'transforms' => [['op' => 'trim']]],
            ['header' => 'periode', 'source' => 'period'],
            ['header' => 'heures_travaillees', 'source' => 'worked_minutes', 'transforms' => [['op' => 'hours']]],
            ['header' => 'heures_supplementaires', 'source' => 'overtime_minutes', 'transforms' => [['op' => 'hours']]],
            ['header' => 'jours_absence', 'source' => 'absence_days'],
            ['header' => 'codes_absence', 'source' => 'absence_codes', 'transforms' => [['op' => 'upper']]],
            ['header' => 'frais', 'source' => 'expenses', 'transforms' => [['op' => 'amount']]], // ADR-873 · ADR-898 : same decimal separator as the hours
        ]];
    }

    private function parseCsv(string $csv): array
    {
        $lines = preg_split('/\r\n|\n|\r/', trim($csv));
        if (count($lines) < 2 || count($lines) > 5001) {
            return [];
        }
        $sep = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $head = array_map(fn ($h) => mb_strtolower(trim($h)), str_getcsv($lines[0], $sep));
        $rows = [];
        foreach (array_slice($lines, 1) as $l) {
            if (trim($l) === '') {
                continue;
            }
            $rows[] = array_combine($head, array_pad(array_slice(str_getcsv($l, $sep), 0, count($head)), count($head), ''));
        }

        return $rows;
    }

    private function csvCell(string $v, string $sep): string
    {
        // neutralise spreadsheet formulas and quote when needed
        if ($v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v)) {
            $v = "'".$v;
        }

        return (str_contains($v, $sep) || str_contains($v, '"') || str_contains($v, "\n")) ? '"'.str_replace('"', '""', $v).'"' : $v;
    }

    private function conflict(IntegrationSyncRun $run, int $employeeId, array $diff): void
    {
        IntegrationSyncConflict::query()->create(['company_id' => $run->company_id, 'integration_connection_id' => $run->integration_connection_id,
            'resource_type' => 'employee', 'resource_id' => $employeeId, 'diff' => $diff, 'status' => 'open']);
    }

    private function item(IntegrationSyncRun $run, array $p, string $status): void
    {
        IntegrationSyncItem::query()->create(['integration_sync_run_id' => $run->id, 'resource_ref' => 'line:'.$p['line'], 'action' => $p['action'], 'status' => $status, 'error_code' => $p['code'] ?? null]);
    }

    private function audit(int $companyId, string $action, int $id, array $after): void
    {
        try {
            app(AuditLogger::class)->logCompany($companyId, 'integrations.'.$action, 'integration', (string) $id, ['diffAfter' => $after]);
        } catch (\Throwable) {
        }
    }
}
