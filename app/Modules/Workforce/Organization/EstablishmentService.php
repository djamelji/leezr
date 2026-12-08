<?php

namespace App\Modules\Workforce\Organization;

use App\Core\Audit\AuditLogger;
use App\Core\Markets\CompanyMarket;
use App\Core\Markets\Market;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\WorkLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * C1 (ADR-907, D07 / D51–D54) — the establishments of ONE company (tenant-isolated) : legal entity, free legal
 * identifier (its format belongs to the Market), Market subdivision (declared by Platform for the company's Market) and
 * time zone. A zone outside the Market's admitted zones is accepted but reported. One primary establishment at most.
 * Archiving keeps history. Attaching an existing CONTRACT to an establishment is a contract change (amendment, C2).
 */
final class EstablishmentService
{
    public function overview(int $companyId): array
    {
        $market = CompanyMarket::of($companyId);
        $rows = Establishment::withoutGlobalScopes()->where('company_id', $companyId)->orderByDesc('is_primary')->orderBy('name')->get();
        $places = DB::table('workforce_work_locations')->where('company_id', $companyId)->whereNotNull('establishment_id')
            ->selectRaw('establishment_id, count(*) as n')->groupBy('establishment_id')->pluck('n', 'establishment_id');

        return [
            'establishments' => $rows->map(fn ($e) => $e->toArray() + ['locations' => (int) ($places[$e->id] ?? 0)])->values(),
            'market' => $market ? ['key' => $market->key, 'timezone' => $market->timezone, 'admitted_timezones' => $this->zones($market->key)] : null,
            // ADR-918.1 : the DSN « no convention » markers (9999 / 9998) are never offered as a convention
            // ADR-938 : the conventions the trade proposes for the company's activity, + those already in use ; any other one is
            // found by the explicit search (« Autre convention ») and needs a justification
            'conventions' => $market ? $this->proposed($companyId, $rows->pluck('convention_collective_id')->filter()->all()) : [],
            'subdivisions' => $market ? DB::table('market_subdivisions')->where('market_key', $market->key)->orderBy('sort_order')->orderBy('name')->get(['key', 'name', 'timezone']) : [],
        ];
    }

    public function create(int $companyId, array $data): array
    {
        $data = $this->checked($companyId, $data);
        $e = DB::transaction(function () use ($companyId, $data) {
            if ($data['is_primary']) {
                Establishment::withoutGlobalScopes()->where('company_id', $companyId)->update(['is_primary' => false]);
            }

            return Establishment::withoutGlobalScopes()->create($data + ['company_id' => $companyId]);
        });
        app(AuditLogger::class)->logCompany($companyId, 'workforce.establishment_created', 'workforce_establishment', (string) $e->id, ['diffAfter' => $data]);

        return ['establishment' => $e, 'warnings' => $this->warnings($companyId, $data)];
    }

    /**
     * ADR-954.6 (A) — the answer « yes » to « do your people mainly work at the head office ? » : the first establishment is
     * the head office (name, registration number, address, the Market's zone), primary. Only when the company has none yet ;
     * never created without that answer.
     */
    public function fromHeadOffice(int $companyId): array
    {
        if (Establishment::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('archived_at')->exists()) {
            throw ValidationException::withMessages(['establishment' => __('establishments.already_has_one')]);
        }
        $c = \App\Core\Models\Company::query()->findOrFail($companyId);
        $address = trim(implode(' ', array_filter([$c->address_street, $c->address_complement, $c->address_postal_code, $c->address_city]))) ?: null;

        return $this->create($companyId, ['name' => $c->name, 'legal_identifier' => $c->siret ?: null, 'address' => $address,
            'timezone' => CompanyMarket::of($companyId)?->timezone, 'is_primary' => true]);
    }

    public function update(int $companyId, int $id, array $data): array
    {
        $e = Establishment::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($id);
        $data = $this->checked($companyId, $data);
        $before = $e->only(array_keys($data));
        DB::transaction(function () use ($companyId, $e, $data) {
            if ($data['is_primary']) {
                Establishment::withoutGlobalScopes()->where('company_id', $companyId)->whereKeyNot($e->id)->update(['is_primary' => false]);
            }
            $e->update($data);
        });
        app(AuditLogger::class)->logCompany($companyId, 'workforce.establishment_updated', 'workforce_establishment', (string) $e->id, ['diffBefore' => $before, 'diffAfter' => $data]);

        return ['establishment' => $e->fresh(), 'warnings' => $this->warnings($companyId, $data)];
    }

    public function archive(int $companyId, int $id, bool $archive): Establishment
    {
        $e = Establishment::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($id);
        $e->update(['archived_at' => $archive ? now() : null, 'is_primary' => $archive ? false : $e->is_primary]);
        app(AuditLogger::class)->logCompany($companyId, $archive ? 'workforce.establishment_archived' : 'workforce.establishment_restored', 'workforce_establishment', (string) $e->id);

        return $e->fresh();
    }

    /** The establishment of a place : one of THIS company's active establishments (tenant isolation), or none. */
    public function attachLocation(WorkLocation $location, ?int $establishmentId): void
    {
        if ($establishmentId && ! Establishment::withoutGlobalScopes()->where('company_id', $location->company_id)->whereNull('archived_at')->whereKey($establishmentId)->exists()) {
            throw new \DomainException(__('establishments.unknown'));
        }
        $location->forceFill(['establishment_id' => $establishmentId])->save();
    }

    public function assertAttachable(int $companyId, ?int $establishmentId): void
    {
        if ($establishmentId && ! Establishment::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('archived_at')->whereKey($establishmentId)->exists()) {
            throw new \DomainException(__('establishments.unknown'));
        }
    }

    /** ADR-938 — the trade's proposals for the company + the company's confirmed convention + `$inUse` (id, idcc, short_name). */
    private function proposed(int $companyId, array $inUse = []): array
    {
        $company = \App\Core\Models\Company::query()->findOrFail($companyId);
        $ids = collect(app(\App\Modules\Workforce\Conventions\ConventionDiscovery::class)->forCompany($company)['candidates'])->pluck('id')
            ->merge(array_filter([$company->convention_confirmed_at ? $company->default_convention_collective_id : null]))->merge($inUse)->map(fn ($v) => (int) $v)->unique()->all();

        return \App\Core\Workforce\ConventionCollective::query()->whereIn('id', $ids)->orderBy('idcc')->get(['id', 'idcc', 'short_name'])
            ->filter(fn ($c) => \App\Modules\Workforce\Conventions\Sources\ConventionIdcc::isConvention((string) $c->idcc))->values()->all();
    }

    private function checked(int $companyId, array $data): array
    {
        $marketKey = CompanyMarket::keyOf($companyId);
        if (! empty($data['subdivision_key']) && ! DB::table('market_subdivisions')->where('market_key', (string) $marketKey)->where('key', $data['subdivision_key'])->exists()) {
            throw ValidationException::withMessages(['subdivision_key' => __('establishments.unknown_subdivision')]);
        }
        $data['is_primary'] = (bool) ($data['is_primary'] ?? false);
        // C2.1 — the establishment's convention must belong to the company's Market ; never deduced from the JobDomain
        if (! empty($data['convention_collective_id']) && ! \App\Core\Workforce\ConventionCollective::query()->whereKey($data['convention_collective_id'])->where('market_key', (string) $marketKey)->get(['idcc'])
            ->contains(fn ($c) => \App\Modules\Workforce\Conventions\Sources\ConventionIdcc::isConvention((string) $c->idcc))) { // ADR-918.1 : never a « no convention » marker
            throw ValidationException::withMessages(['convention_collective_id' => __('establishments.convention_other_market')]);
        }
        // ADR-938 : a convention the trade does not propose (and that is not the company's) needs a justification
        if (! empty($data['convention_collective_id']) && ! collect($this->proposed($companyId))->pluck('id')->contains((int) $data['convention_collective_id'])
            && mb_strlen(trim((string) ($data['convention_justification'] ?? ''))) < 10) {
            throw ValidationException::withMessages(['convention_justification' => __('conventions.other_needs_justification')]);
        }
        if (array_key_exists('convention_collective_id', $data) && empty($data['convention_collective_id'])) {
            $data['convention_justification'] = null;
            $data['convention_scope'] = null; // ADR-918 : no sub-sector without a convention of its own
        }
        // ADR-918.1 : a sub-sector must exist in the establishment's OWN convention (never another convention's grid)
        if (! empty($data['convention_scope'])) {
            $slugs = \App\Core\Workforce\ConventionCollectiveRule::query()->where('convention_collective_id', (int) ($data['convention_collective_id'] ?? 0))->whereNotNull('annex')->pluck('annex')
                ->map(fn ($a) => \App\Modules\Workforce\Conventions\Extraction\ArticleContext::slugOf((string) $a))->unique()->all();
            if (! in_array($data['convention_scope'], $slugs, true)) {
                throw ValidationException::withMessages(['convention_scope' => __('establishments.scope_not_in_convention')]);
            }
        }

        return $data;
    }

    private function zones(string $marketKey): array
    {
        return Market::query()->where('key', $marketKey)->first()?->admittedZones() ?? [];
    }

    /** D52 — a zone outside the Market's admitted zones is reported, never silently accepted as normal. */
    private function warnings(int $companyId, array $data): array
    {
        $key = CompanyMarket::keyOf($companyId);
        if (! empty($data['timezone']) && $key && ! in_array($data['timezone'], $this->zones($key), true)) {
            return [__('establishments.zone_not_admitted', ['zone' => $data['timezone'], 'market' => $key])];
        }

        return [];
    }
}
