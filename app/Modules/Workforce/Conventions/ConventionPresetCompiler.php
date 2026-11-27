<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;

/**
 * ADR-916 — refreshes the presets of a convention after each validation : for every professional category (and the
 * general provisions) and every effective date of a validated provision from today on, the convention-driven part of
 * the configuration (provisions, classifications, functions, working-time values coming from the convention) is
 * compiled by the single resolver and stored when it changed. Read by Platform previews and the change analysis.
 */
final class ConventionPresetCompiler
{
    public function __construct(private readonly CompanyConfigurationResolver $resolver) {}

    /** @return array{snapshots: int, changed: int} */
    public function compile(ConventionCollective $cc): array
    {
        $categories = ConventionCategory::query()->where('convention_collective_id', $cc->id)->whereNull('archived_at')->pluck('key')->prepend('')->unique()->values();
        $today = now()->toDateString();
        $dates = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->get()->filter(fn ($r) => $r->isApplicable())
            ->map(fn ($r) => max($today, $r->effective_from?->toDateString() ?? $today))->push($today)->unique()->sort()->values();
        $changed = 0;
        $n = 0;
        // ADR-918 : and every sub-sector a validated provision is limited to ('' = no sub-sector chosen)
        $scopes = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->whereNotNull('annex')->get()->filter(fn ($r) => $r->isApplicable())
            ->map(fn ($r) => Extraction\ArticleContext::slugOf((string) $r->annex))->unique()->prepend('')->values();
        foreach ($categories as $cat) {
            foreach ($scopes as $scope) {
            foreach ($dates as $date) {
                $c = $this->resolver->resolve(['jobdomain_key' => '', 'market_key' => (string) $cc->market_key, 'convention_id' => $cc->id, 'category' => $cat ?: null,
                    'scope' => $scope ?: null, 'date' => $date]);
                $content = ['provisions' => $c['provisions'], 'classifications' => $c['classifications'], 'functions' => $c['convention_functions'],
                    'work' => collect(['work_time', 'breaks', 'planning', 'organization'])->mapWithKeys(fn ($s) => [$s => collect($c[$s])->filter(fn ($r) => $r['source'] === 'convention' || $r['blocked'] !== [])->all()])->all(),
                    'flags' => $c['blocked']];
                $hash = hash('sha256', json_encode($content));
                $key = $scope ? $cat.'@'.$scope : (string) $cat; // category@sub-sector
                $snap = ConventionPresetSnapshot::query()->where('convention_collective_id', $cc->id)->where('category_key', $key)->whereDate('effective_from', $date)->first()
                    ?? new ConventionPresetSnapshot(['convention_collective_id' => $cc->id, 'category_key' => $key, 'effective_from' => $date]);
                $n++;
                if ($snap->exists && $snap->content_hash === $hash) {
                    continue;
                }
                $snap->fill(['content' => $content, 'content_hash' => $hash, 'compiled_at' => now()])->save();
                $changed++;
            }
            }
        }

        return ['snapshots' => $n, 'changed' => $changed];
    }
}
