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
            'conventions' => $market ? \App\Core\Workforce\ConventionCollective::query()->where('market_key', $market->key)->where('is_active', true)->orderBy('idcc')->get(['id', 'idcc', 'short_name']) : [],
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

    private function checked(int $companyId, array $data): array
    {
        $marketKey = CompanyMarket::keyOf($companyId);
        if (! empty($data['subdivision_key']) && ! DB::table('market_subdivisions')->where('market_key', (string) $marketKey)->where('key', $data['subdivision_key'])->exists()) {
            throw ValidationException::withMessages(['subdivision_key' => __('establishments.unknown_subdivision')]);
        }
        $data['is_primary'] = (bool) ($data['is_primary'] ?? false);
        // C2.1 — the establishment's convention must belong to the company's Market ; never deduced from the JobDomain
        if (! empty($data['convention_collective_id']) && ! \App\Core\Workforce\ConventionCollective::query()->whereKey($data['convention_collective_id'])->where('market_key', (string) $marketKey)->exists()) {
            throw ValidationException::withMessages(['convention_collective_id' => __('establishments.convention_other_market')]);
        }
        if (array_key_exists('convention_collective_id', $data) && empty($data['convention_collective_id'])) {
            $data['convention_justification'] = null;
            $data['convention_scope'] = null; // ADR-918 : no sub-sector without a convention of its own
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
