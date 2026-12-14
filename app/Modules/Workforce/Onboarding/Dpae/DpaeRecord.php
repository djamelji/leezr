<?php

namespace App\Modules\Workforce\Onboarding\Dpae;

use Illuminate\Database\Eloquent\Model;

/** M-D.2 — one statement of a DPAE made by the Company outside Leezr. Append-only (the database refuses any change). */
class DpaeRecord extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'workforce_dpae_records';

    protected $fillable = ['company_id', 'employee_id', 'onboarding_invitation_id', 'declared_on', 'reference', 'proof_path', 'proof_scan_engine', 'proof_scanned_at', 'note', 'corrects_id', 'actor_id'];

    protected $casts = ['declared_on' => 'date', 'proof_scanned_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \RuntimeException('M-D.2: the DPAE records of a hiring are append-only'));
        static::deleting(fn () => throw new \RuntimeException('M-D.2: the DPAE records of a hiring are append-only'));
    }
}
