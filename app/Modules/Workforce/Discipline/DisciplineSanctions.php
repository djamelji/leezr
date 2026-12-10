<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;

/**
 * ADR-962.81 — what the Workforce engine can carry (a TECHNICAL capability, never a Market datum : publishing a catalogue
 * never makes pronounceable a measure whose workflow does not exist) and the reading of the VALIDATED Market catalogue.
 */
final class DisciplineSanctions
{
    /** The MVP : only these may be pronounced once D5b ships (documents, regulatory checks, notification). */
    public const SUPPORTED = ['written_warning', 'blame'];

    /**
     * The validated catalogue in force for a Market, or null (« not validated » : said, never guessed).
     *
     * @return array{version_id: int, sanctions: list<array<string, mixed>>}|null
     */
    public static function catalog(?string $marketKey, ?string $today = null): ?array
    {
        $m = $marketKey ? MarketRuleSet::applicable($marketKey, 'workforce', 'discipline_sanctions', $today ?? now()->toDateString()) : null;
        if (! $m || $m->effectiveReviewStatus() !== 'validated') {
            return null;
        }
        $value = (array) ($m->reviewed_value ?? $m->value);
        try {
            app(DisciplineSanctionCatalogValidator::class)->validate($value);
        } catch (\InvalidArgumentException) {
            return null; // an invalid validated catalogue is unusable, never half-read
        }

        return ['version_id' => (int) $m->id, 'sanctions' => array_map(fn (array $e) => $e + ['supported' => in_array($e['code'], self::SUPPORTED, true)], $value['sanctions'])];
    }

    /**
     * The company scale, joined to the validated catalogue : only entries still in the catalogue, enabled, with the
     * company wording. Empty when the scale is not confirmed.
     *
     * @return list<array<string, mixed>>
     */
    public static function scale(Company $company): array
    {
        $settings = DisciplineSettings::query()->where('company_id', $company->id)->first();
        $catalog = self::catalog($company->market_key);
        if (! $settings?->scale_confirmed_at || ! $catalog) {
            return [];
        }
        $byCode = collect($catalog['sanctions'])->keyBy('code');

        return collect($settings->scale ?? [])->filter(fn ($s) => ($s['enabled'] ?? false) && $byCode->has($s['code']))
            ->map(fn ($s) => $byCode[$s['code']] + ['label' => $s['label'] ?: $byCode[$s['code']]['name']])->values()->all();
    }
}
