<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Audit\AuditLogger;
use App\Core\Markets\Market;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * C1 (ADR-907, D52 / D53) — the geography of a Market as DATA governed by Platform : admitted time zones (the default
 * zone is always admitted) and subdivisions (regions, territories) that may carry their own rule versions and public
 * holidays. Nothing is pre-filled. Every change is audited ; a subdivision still in use cannot be removed.
 */
final class MarketGeographyService
{
    public function subdivisions(string $marketKey)
    {
        return DB::table('market_subdivisions')->where('market_key', $marketKey)->orderBy('sort_order')->orderBy('name')->get(['key', 'name', 'timezone']);
    }

    public function exists(string $marketKey, string $subKey): bool
    {
        return DB::table('market_subdivisions')->where('market_key', $marketKey)->where('key', $subKey)->exists();
    }

    public function show(string $marketKey): array
    {
        $m = Market::query()->where('key', $marketKey)->firstOrFail();

        return ['default_timezone' => $m->timezone, 'admitted_timezones' => $m->admittedZones(), 'subdivisions' => $this->subdivisions($marketKey)];
    }

    public function setZones(string $marketKey, array $zones): array
    {
        $m = Market::query()->where('key', $marketKey)->firstOrFail();
        $before = $m->admittedZones();
        $m->forceFill(['admitted_timezones' => array_values(array_diff(array_unique($zones), [$m->timezone]))])->save();
        app(AuditLogger::class)->logPlatform('market.zones_updated', 'market', $marketKey, ['diffBefore' => ['zones' => $before], 'diffAfter' => ['zones' => $m->admittedZones()]]);

        return $this->show($marketKey);
    }

    public function create(string $marketKey, array $data): array
    {
        $this->assertZone($marketKey, $data['timezone'] ?? null);
        if ($data['key'] === 'national' || $this->exists($marketKey, $data['key'])) {
            throw ValidationException::withMessages(['key' => __('market_rules.subdivision_exists')]);
        }
        DB::table('market_subdivisions')->insert($data + ['market_key' => $marketKey, 'created_at' => now(), 'updated_at' => now()]);
        app(AuditLogger::class)->logPlatform('market.subdivision_created', 'market', $marketKey, ['diffAfter' => $data]);

        return $this->show($marketKey);
    }

    public function update(string $marketKey, string $subKey, array $data): array
    {
        $row = DB::table('market_subdivisions')->where('market_key', $marketKey)->where('key', $subKey)->first() ?? abort(404);
        $this->assertZone($marketKey, $data['timezone'] ?? null);
        DB::table('market_subdivisions')->where('id', $row->id)->update($data + ['updated_at' => now()]);
        app(AuditLogger::class)->logPlatform('market.subdivision_updated', 'market', $marketKey, ['diffBefore' => (array) $row, 'diffAfter' => $data]);

        return $this->show($marketKey);
    }

    public function delete(string $marketKey, string $subKey): array
    {
        $row = DB::table('market_subdivisions')->where('market_key', $marketKey)->where('key', $subKey)->first() ?? abort(404);
        $used = DB::table('market_rule_sets')->where('market_key', $marketKey)->where('scope', $subKey)->exists()
            || DB::table('market_public_holidays')->where('market_key', $marketKey)->where('scope', $subKey)->exists()
            || DB::table('workforce_establishments')->join('companies', 'companies.id', '=', 'workforce_establishments.company_id')
                ->where('companies.market_key', $marketKey)->where('workforce_establishments.subdivision_key', $subKey)->exists();
        if ($used) {
            throw ValidationException::withMessages(['key' => __('market_rules.subdivision_in_use')]);
        }
        DB::table('market_subdivisions')->where('id', $row->id)->delete();
        app(AuditLogger::class)->logPlatform('market.subdivision_deleted', 'market', $marketKey, ['diffBefore' => (array) $row]);

        return $this->show($marketKey);
    }

    private function assertZone(string $marketKey, ?string $zone): void
    {
        $m = Market::query()->where('key', $marketKey)->firstOrFail();
        if ($zone && ! in_array($zone, $m->admittedZones(), true)) {
            throw ValidationException::withMessages(['timezone' => __('market_rules.zone_not_admitted')]);
        }
    }
}
