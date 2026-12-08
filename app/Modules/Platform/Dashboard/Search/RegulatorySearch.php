<?php

namespace App\Modules\Platform\Dashboard\Search;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\Establishment;
use App\Modules\Workforce\Conventions\Sources\ConventionIdcc;

/**
 * ADR-949 — global search reaches the regulatory screens that already exist (ADR-919 : no autonomous referential page).
 * Trades → their file ; collective agreements (IDCC or name) → Conventions of the trade that works with them ;
 * markets → their page. Each group is gated by the SAME rights as the screen it opens — never a new permission.
 */
class RegulatorySearch
{
    public const TRADE_RIGHTS = ['manage_jobdomains', 'view_jobdomains', 'review_market_rules_legal'];

    public const MARKET_RIGHTS = ['manage_markets', 'view_markets', 'publish_market_rules'];

    /** @param  callable(string): bool  $can */
    public function groups(string $q, callable $can): array
    {
        $like = '%'.$q.'%';
        $any = fn (array $rights) => collect($rights)->contains(fn ($r) => $can($r));
        $groups = [];

        if ($any(self::TRADE_RIGHTS)) {
            $trades = Jobdomain::query()->where(fn ($w) => $w->where('label', 'LIKE', $like)->orWhere('key', 'LIKE', $like))
                ->limit(5)->get(['id', 'key', 'label']);
            if ($trades->isNotEmpty()) {
                $groups[] = ['title' => 'Trades', 'children' => $trades->map(fn ($j) => [
                    'title' => $j->label, 'icon' => 'tabler-briefcase',
                    'url' => ['name' => 'platform-jobdomains-id-tab', 'params' => ['id' => $j->id, 'tab' => 'general']],
                ])->values()->all()];
            }

            $conventions = ConventionCollective::query()
                // IDCC are stored without leading zeros (« 16 ») while people type the official form (« 0016 »)
                ->where(fn ($w) => $w->where('idcc', 'LIKE', $like)->orWhere('short_name', 'LIKE', $like)->orWhere('full_name', 'LIKE', $like)
                    ->when(ctype_digit($q) && ltrim($q, '0') !== '', fn ($d) => $d->orWhere('idcc', ltrim($q, '0'))))
                ->orderBy('idcc')->limit(15)->get(['id', 'idcc', 'short_name', 'full_name'])
                ->filter(fn ($c) => ConventionIdcc::isConvention($c->idcc))->take(5);
            if ($conventions->isNotEmpty()) {
                $groups[] = ['title' => 'Collective agreements', 'children' => $conventions->map(fn ($c) => [
                    'title' => 'IDCC '.(ctype_digit((string) $c->idcc) ? str_pad((string) $c->idcc, 4, '0', STR_PAD_LEFT) : $c->idcc).' · '.($c->short_name ?: $c->full_name), 'icon' => 'tabler-scale',
                    'url' => $this->conventionTarget($c->id),
                ])->values()->all()];
            }
        }

        if ($any(self::MARKET_RIGHTS)) {
            $markets = Market::query()->where(fn ($w) => $w->where('name', 'LIKE', $like)->orWhere('key', 'LIKE', $like))
                ->limit(5)->get(['key', 'name']);
            if ($markets->isNotEmpty()) {
                $groups[] = ['title' => 'Markets', 'children' => $markets->map(fn ($m) => [
                    'title' => $m->name.' ('.$m->key.')', 'icon' => 'tabler-world',
                    'url' => ['name' => 'platform-markets-key', 'params' => ['key' => $m->key]],
                ])->values()->all()];
            }
        }

        return $groups;
    }

    /** The trade whose companies (or establishments) apply the convention ; the only trade when there is one ; else the trades list. */
    private function conventionTarget(int $conventionId): array
    {
        $companyId = Company::query()->where('default_convention_collective_id', $conventionId)->value('id')
            ?? Establishment::withoutGlobalScopes()->where('convention_collective_id', $conventionId)->value('company_id');
        $key = $companyId ? Company::query()->whereKey($companyId)->value('jobdomain_key') : null;
        $tradeId = $key ? Jobdomain::query()->where('key', $key)->value('id') : null;
        if (! $tradeId && Jobdomain::query()->count() === 1) {
            $tradeId = Jobdomain::query()->value('id');
        }

        return $tradeId
            ? ['name' => 'platform-jobdomains-id-tab', 'params' => ['id' => $tradeId, 'tab' => 'rules'], 'query' => ['convention' => $conventionId]]
            : ['name' => 'platform-catalog-tab', 'params' => ['tab' => 'jobdomains']];
    }
}
