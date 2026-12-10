<?php

namespace App\Modules\Workforce\Discipline\Http;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineCaseEvent;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineSanctions;

/** ADR-962.81/82 — a disciplinary case as the HR screens read it (never the employee's view). */
final class DisciplineCasePresenter
{
    public static function present(DisciplineCase $c, bool $detail): array
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $c->company_id)->find($c->employee_id);
        $company = \App\Core\Models\Company::find($c->company_id);
        $planned = $c->planned_sanction ? collect(DisciplineSanctions::scale($company))->firstWhere('code', $c->planned_sanction) : null;
        $out = ['id' => $c->id, 'employee' => ['id' => $c->employee_id, 'name' => $e ? trim($e->first_name.' '.$e->last_name) : null],
            'status' => $c->status, 'status_label' => __('discipline.case_status.'.$c->status), 'path' => $c->path, 'path_label' => __('discipline.case_path.'.$c->path),
            'planned_sanction' => $c->planned_sanction, 'planned_label' => $planned['label'] ?? $c->planned_sanction,
            'opened_at' => $c->created_at?->toIso8601String(), 'convocation_sent_on' => $c->convocation_sent_on?->toDateString(),
            'interview_on' => $c->interview_on?->toDateString(), 'interview_held_on' => $c->interview_held_on?->toDateString(), 'lock_version' => (int) $c->lock_version,
            'automatic' => $c->origin === 'automatic' ? ['rule_id' => (int) $c->auto_rule_id, 'rule_version' => (int) $c->auto_rule_version] : null];
        if ($detail) {
            $market = $company?->market_key;
            // facts it holds now, or held (released / dismissed with this case's reason)
            $factIds = collect(DisciplineCaseEvent::query()->where('case_id', $c->id)->where('event', 'opened')->value('payload')['facts'] ?? []);
            $out += ['other_open_cases' => DisciplineCase::query()->where('company_id', $c->company_id)->where('employee_id', $c->employee_id) // ADR-962.84 : known before deciding
                ->where('id', '!=', $c->id)->where('status', DisciplineCase::STATUS_DRAFT)->count(),
                'summary' => $c->summary, 'convocation_mode' => $c->convocation_mode, 'interview_report' => $c->interview_report,
                'close_reason' => $c->close_reason, 'closed_at' => $c->closed_at?->toIso8601String(),
                'facts' => DisciplineFact::query()->where('company_id', $c->company_id)->whereIn('id', $factIds)->orderBy('occurred_on')->get()
                    ->map(fn ($f) => WorkIncidentController::presentFact($f, $market))->values(),
                'events' => DisciplineCaseEvent::query()->where('case_id', $c->id)->orderBy('id')->get()->map(fn ($ev) => ['event' => $ev->event,
                    'event_label' => __('discipline.case_event.'.$ev->event), 'at' => $ev->created_at?->toIso8601String(), 'reason' => $ev->payload['reason'] ?? null])->values(),
                'regulatory_available' => DisciplineSanctions::catalog($market) !== null];
            // ADR-962.82 — the decision, what blocks pronouncing today, the sanction and its pieces, the antecedents
            $today = now()->toDateString();
            $s = \App\Modules\Workforce\Discipline\DisciplineSanction::query()->where('case_id', $c->id)->first();
            $ready = $c->status === DisciplineCase::STATUS_DRAFT ? app(\App\Modules\Workforce\Discipline\DisciplineDecisionService::class)->readiness($c, $company, $today) : null;
            $out += ['decision' => $c->decision_sanction ? ['sanction' => $c->decision_sanction, 'label' => collect(DisciplineSanctions::scale($company))->firstWhere('code', $c->decision_sanction)['label'] ?? $c->decision_sanction,
                    'text' => $c->decision_text, 'version' => (int) $c->decision_version, 'decided_by' => $c->decided_by, 'decided_at' => $c->decided_at?->toIso8601String(),
                    'approved' => $c->approved_by && (int) $c->approved_version === (int) $c->decision_version, 'approved_at' => $c->approved_at?->toIso8601String()] : null,
                'scale' => collect(DisciplineSanctions::scale($company))->where('supported', true)->map(fn ($e) => ['code' => $e['code'], 'label' => $e['label'], 'interview' => $e['interview']])
                    ->filter(fn ($e) => $c->path === 'interview' || $e['interview'] === 'optional')->values(),
                'four_eyes' => (bool) \App\Modules\Workforce\Discipline\DisciplineSettings::query()->where('company_id', $c->company_id)->value('four_eyes'),
                'readiness' => $ready ? ['blocking' => $ready['blocking'], 'blocking_labels' => array_map(fn ($b) => __('discipline.blocking.'.$b), $ready['blocking']),
                    'earliest' => $ready['regulatory']['earliest'] ?? null, 'latest' => $ready['regulatory']['latest'] ?? null] : null,
                'sanction' => $s ? ['id' => $s->id, 'label' => $s->label, 'status' => $s->status, 'status_label' => __('discipline.sanction_status.'.$s->status),
                    'pronounced_on' => $s->pronounced_on->toDateString(), 'notification_mode' => $s->notification_mode, 'notified_on' => $s->notified_on?->toDateString(),
                    'received_on' => $s->received_on?->toDateString(), 'regulatory' => $s->regulatory, 'lock_version' => (int) $s->lock_version,
                    'cancelled_at' => $s->cancelled_at?->toIso8601String(), 'cancel_category' => $s->cancel_category,
                    'cancel_category_label' => $s->cancel_category ? __('discipline.cancel_category.'.$s->cancel_category) : null, 'cancel_reason' => $s->cancel_reason] : null,
                'cancel_categories' => collect(\App\Modules\Workforce\Discipline\DisciplineSanction::CANCEL_CATEGORIES)->map(fn ($k) => ['value' => $k, 'title' => __('discipline.cancel_category.'.$k)])->values(),
                'notification_modes' => collect(DisciplineSanctions::catalog($market)['sanctions'] ?? [])->firstWhere('code', $s->code ?? $c->decision_sanction)['notification_modes'] ?? [],
                'documents' => \App\Modules\Workforce\Discipline\DisciplineCaseDocument::query()->where('case_id', $c->id)->orderBy('id')->get()
                    ->map(fn ($d) => ['id' => $d->id, 'kind' => $d->kind, 'purpose' => $d->purpose, 'name' => $d->name, 'size' => (int) $d->size, 'origin' => $d->origin,
                        'template' => $d->template_code ? ['code' => $d->template_code, 'version' => (int) $d->template_version] : null, 'sha256' => $d->sha256,
                        'outdated' => $d->kind === 'prepared_letter' && $d->purpose === 'sanction' && (int) $d->decision_version !== (int) $c->decision_version])->values(),
                // ADR-962.83 — letters that can be prepared now, and the prepared one usable per purpose
                'letters' => ['available' => app(\App\Modules\Workforce\Discipline\DisciplineLetterService::class)->available($c),
                    'usable' => collect(\App\Modules\Workforce\Discipline\DisciplineLetterService::PURPOSES)->mapWithKeys(fn ($p) => [$p => ($u = \App\Modules\Workforce\Discipline\DisciplineLetterService::usable($c, $p)) ? ['id' => $u->id, 'name' => $u->name] : null])],
                'antecedents' => \App\Modules\Workforce\Discipline\DisciplineDecisionService::antecedents($company, (int) $c->employee_id, (int) $c->id,
                    $c->convocation_sent_on?->toDateString() ?? $today)];
        }

        return $out;
    }

}
