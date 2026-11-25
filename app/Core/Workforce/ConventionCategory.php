<?php

namespace App\Core\Workforce;

use Illuminate\Database\Eloquent\Model;

/**
 * C2.1 (ADR-907) — a normalized professional category, published as DATA by the Platform with its source : for one
 * convention (its own classification), or for a Market when `convention_collective_id` is null. A contract points to one
 * (`category_ref_id`) once HR has confirmed the correspondence with its free-text category ; rule populations use `key`.
 */
class ConventionCategory extends Model
{
    protected $table = 'convention_categories';

    protected $fillable = ['market_key', 'convention_collective_id', 'key', 'label', 'source', 'reference', 'archived_at'];

    protected $casts = ['archived_at' => 'datetime', 'convention_collective_id' => 'integer'];

    /** The categories usable under a convention : its own, then the Market's. */
    public static function usable(string $marketKey, ?int $conventionId)
    {
        return static::query()->where('market_key', $marketKey)->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('convention_collective_id')->when($conventionId, fn ($w) => $w->orWhere('convention_collective_id', $conventionId)))
            ->orderByRaw('convention_collective_id is null')->orderBy('label')->get();
    }
}
