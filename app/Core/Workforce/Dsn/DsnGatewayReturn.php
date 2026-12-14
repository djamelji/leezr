<?php

namespace App\Core\Workforce\Dsn;

use App\Core\Workforce\DsnDeclaration;
use Illuminate\Database\Eloquent\Model;

/**
 * M-D.2 — one answer of the organisation or one decision about a DSN declaration. Append-only (the database refuses any
 * update or deletion) : the history of a declaration is read, never rewritten.
 */
class DsnGatewayReturn extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['aee', 'cco', 'ban', 'pending', 'transmission_uncertain', 'poll_timeout', 'resolution'];

    public const DECISIONS = ['received', 'not_received', 'accepted', 'rejected'];

    protected $table = 'workforce_dsn_gateway_returns';

    protected $fillable = ['company_id', 'dsn_declaration_id', 'kind', 'late', 'source', 'gateway_status', 'decision', 'reference',
        'report_path', 'proof_path', 'proof_scan_engine', 'proof_scanned_at', 'note', 'actor_id', 'received_at'];

    protected $casts = ['late' => 'boolean', 'received_at' => 'datetime', 'proof_scanned_at' => 'datetime'];

    /** M-D.2 — an operator's decision counts only with a proof the antivirus declared clean (recorded with the row) */
    public function proofCleared(): bool
    {
        return $this->proof_path !== null && $this->proof_scanned_at !== null;
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \RuntimeException('M-D.2: the history of a DSN declaration is append-only'));
        static::deleting(fn () => throw new \RuntimeException('M-D.2: the history of a DSN declaration is append-only'));
    }

    /** append one row ; never fails the business operation it documents when the table is not migrated yet */
    public static function record(DsnDeclaration $d, string $kind, array $attributes = []): ?self
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('workforce_dsn_gateway_returns')) {
            return null;
        }

        return self::query()->create($attributes + [
            'company_id' => $d->company_id,
            'dsn_declaration_id' => $d->id,
            'kind' => $kind,
            'source' => 'gateway',
            'received_at' => now(),
        ]);
    }

    /** the declaration's history, oldest first */
    public static function historyOf(DsnDeclaration $d): \Illuminate\Support\Collection
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('workforce_dsn_gateway_returns')) {
            return collect();
        }

        return self::query()->where('company_id', $d->company_id)->where('dsn_declaration_id', $d->id)->orderBy('id')->get();
    }
}
