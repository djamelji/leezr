<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ADR-962.84 — the automation switches and rules : a changed rule takes a new version ; nothing is ever deleted. */
class DisciplineAutomationSettings
{
    public function switches(Company $company, bool $enabled, bool $draftWarning, int $actorId): DisciplineSettings
    {
        return DB::transaction(function () use ($company, $enabled, $draftWarning) {
            $s = DisciplineSettings::query()->lockForUpdate()->firstOrNew(['company_id' => $company->id]);
            $s->forceFill(['automation_enabled' => $enabled, 'automation_draft_warning' => $draftWarning, 'lock_version' => (int) $s->lock_version + 1])->save();

            return $s;
        });
    }

    public function storeRule(Company $company, ?int $ruleId, array $data, int $actorId): DisciplineRule
    {
        $natures = array_values(array_unique($data['natures']));
        if (array_diff($natures, DisciplineAutomation::natures())) {
            throw ValidationException::withMessages(['natures' => __('discipline.errors.nature_unknown')]);
        }

        return DB::transaction(function () use ($company, $ruleId, $data, $natures, $actorId) {
            $rule = $ruleId ? DisciplineRule::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($ruleId) : new DisciplineRule(['company_id' => $company->id, 'version' => 0]);
            $from = $data['effective_from'];
            // no silent historical replay : a new or moved date of effect is never in the past
            if ((! $rule->exists || $rule->effective_from->toDateString() !== $from) && $from < now()->toDateString()) {
                throw ValidationException::withMessages(['effective_from' => __('discipline.errors.effective_in_past')]);
            }
            $rule->forceFill(['natures' => $natures, 'threshold' => (int) $data['threshold'], 'window_days' => (int) $data['window_days'], 'effective_from' => $from,
                'active' => (bool) $data['active'], 'version' => (int) $rule->version + 1, 'updated_by' => $actorId])->save();

            return $rule;
        });
    }
}
