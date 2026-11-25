<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use Illuminate\Validation\ValidationException;

/**
 * C2.1 (ADR-907) — the Platform publishes normalized professional categories as DATA, with their source : for a
 * convention (its classification), or for a Market. Companies map their free-text categories to them (HR confirms) ;
 * rule populations target their keys. Nothing is deduced from a JobDomain or a position title.
 */
final class ConventionCategoryService
{
    public function create(array $data): ConventionCategory
    {
        if (! empty($data['convention_collective_id']) && ! ConventionCollective::query()->whereKey($data['convention_collective_id'])->where('market_key', $data['market_key'])->exists()) {
            throw ValidationException::withMessages(['convention_collective_id' => __('market_rules.category_convention_market')]);
        }
        $data['key'] = \Illuminate\Support\Str::slug($data['key'], '_');
        if (ConventionCategory::query()->where('market_key', $data['market_key'])->where('convention_collective_id', $data['convention_collective_id'] ?? null)->where('key', $data['key'])->exists()) {
            throw ValidationException::withMessages(['key' => __('market_rules.category_exists')]);
        }
        $c = ConventionCategory::query()->create($data);
        app(AuditLogger::class)->logPlatform('market.convention_category_created', 'convention_category', (string) $c->id, ['diffAfter' => $data]);

        return $c;
    }

    public function archive(int $id): ConventionCategory
    {
        $c = ConventionCategory::query()->findOrFail($id);
        $c->forceFill(['archived_at' => now()])->save(); // contracts keep their reference (history) ; no new mapping
        app(AuditLogger::class)->logPlatform('market.convention_category_archived', 'convention_category', (string) $c->id, ['diffAfter' => ['archived' => true]]);

        return $c;
    }
}
