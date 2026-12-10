<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.81 — the Discipline module settings : the company scale is confirmed only from the VALIDATED Market catalogue
 * (known codes, at least one enabled measure), dated and signed ; advanced : four-eyes validation.
 */
final class DisciplineSettingsService
{
    /** @param  list<array{code: string, label?: ?string, enabled: bool}>  $entries */
    public function confirm(Company $company, array $entries, bool $fourEyes, int $actorId): DisciplineSettings
    {
        $catalog = DisciplineSanctions::catalog($company->market_key);
        if (! $catalog) {
            throw ValidationException::withMessages(['scale' => __('discipline.errors.catalog_unavailable')]);
        }
        $codes = collect($catalog['sanctions'])->pluck('code');
        $scale = collect($entries)->map(fn ($e) => ['code' => $e['code'], 'label' => trim((string) ($e['label'] ?? '')), 'enabled' => (bool) $e['enabled']]);
        if ($scale->contains(fn ($e) => ! $codes->contains($e['code']))) {
            throw ValidationException::withMessages(['scale' => __('discipline.errors.scale_unknown_code')]);
        }
        if (! $scale->contains('enabled', true)) {
            throw ValidationException::withMessages(['scale' => __('discipline.errors.scale_empty')]);
        }

        return DB::transaction(function () use ($company, $scale, $catalog, $fourEyes, $actorId) {
            $s = DisciplineSettings::query()->lockForUpdate()->firstOrNew(['company_id' => $company->id]);
            $s->forceFill(['scale' => $scale->values()->all(), 'scale_catalog_version_id' => $catalog['version_id'], 'scale_confirmed_at' => now(),
                'scale_confirmed_by' => $actorId, 'four_eyes' => $fourEyes, 'lock_version' => (int) $s->lock_version + 1])->save();

            return $s;
        });
    }
}
