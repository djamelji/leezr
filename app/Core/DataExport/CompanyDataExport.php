<?php

namespace App\Core\DataExport;

use App\Core\Models\Company;
use App\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-845 (Leezr 4.2 M8) — a requested full data export. Not tenant-scoped by a global scope on purpose
 * (Platform supervision reads every company) : every Company-side query filters `company_id` explicitly.
 */
class CompanyDataExport extends Model
{
    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const READY = 'ready'; // complete archive

    public const PARTIAL = 'partial'; // ADR-846 : archive produced, but some data is missing (listed in manifest.missing)

    public const AWAITING_APPROVAL = 'awaiting_approval'; // ADR-846 : exceptional request, second operator not yet decided

    public const REJECTED = 'rejected';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    public const REVOKED = 'revoked';

    public const IN_PROGRESS = [self::PENDING, self::RUNNING];

    public const AVAILABLE = [self::READY, self::PARTIAL];

    public const ORIGIN_OWNER = 'owner';

    public const ORIGIN_EXCEPTIONAL = 'platform_exceptional';

    /**
     * P2 — requested by a member who is not the owner, through the dedicated right `data_extract.request` : for that member
     * alone, and only the data their own business permissions open (ExposurePolicy::OWNER_ONLY withholds the rest)
     */
    public const ORIGIN_MEMBER = 'member';

    /** P2 — the Company rights of Data Extract (core.settings) ; neither grants any business data */
    public const PERMISSION_REQUEST = 'data_extract.request';

    public const PERMISSION_SUPERVISE = 'data_extract.supervise';

    protected $fillable = ['company_id', 'requested_by_user_id', 'status', 'disk', 'path', 'size_bytes', 'manifest', 'error',
        'started_at', 'finished_at', 'expires_at', 'downloaded_at', 'download_count',
        'origin', 'selection', 'recipient_user_id', 'requested_by_platform_user_id', 'approved_by_platform_user_id', 'approved_at', 'justification', 'authority_check',
        'dispatch_token', 'attempt', 'lease_owner', 'lease_expires_at', 'last_heartbeat_at', 'recoveries', 'last_error', 'abandoned_artifacts'];

    protected $hidden = ['path', 'disk', 'dispatch_token', 'lease_owner', 'abandoned_artifacts']; // the storage location never leaves the server

    protected function casts(): array
    {
        return ['manifest' => 'array', 'selection' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'expires_at' => 'datetime', 'downloaded_at' => 'datetime', 'approved_at' => 'datetime',
            'attempt' => 'integer', 'lease_expires_at' => 'datetime', 'last_heartbeat_at' => 'datetime', 'recoveries' => 'integer', 'abandoned_artifacts' => 'array', 'lock_deferred_at' => 'datetime'];
    }

    /** ADR-974.4 — the published files of the attempt that published (data volumes, then the index when multi-volume) */
    public function volumes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CompanyDataExportVolume::class, 'company_data_export_id')->where('attempt', $this->attempt ?? 0)->orderByRaw("role = 'index'")->orderBy('number');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    /**
     * the owner, the member an exceptional export was delivered to, or (P2) the member who requested their own extraction
     * while they still hold the right to request — nobody else : never a supervisor for someone else's archive, never a
     * Platform operator
     */
    public function isDeliveredTo(User $user, Company $company): bool
    {
        // ADR-982 (D2) : an archive is delivered to ONE person — the owner gets the owner's archives, never a member's own
        // request nor an exceptional archive designated to someone else (they request their own ; supervising is not receiving)
        if (! in_array($this->origin, [self::ORIGIN_MEMBER, self::ORIGIN_EXCEPTIONAL], true)) {
            return $user->isOwnerOf($company);
        }
        if ($this->origin === self::ORIGIN_MEMBER) {
            $own = $this->requested_by_user_id !== null && (int) $this->requested_by_user_id === (int) $user->id ? $user->membershipFor($company) : null;

            return $own !== null && ! $own->isSuspended() && $user->hasCompanyPermission($company, self::PERMISSION_REQUEST);
        }
        // ADR-966.23 : the designated recipient of an approved exceptional export, while an active (not suspended) member
        $membership = $this->recipient_user_id !== null && $this->recipient_user_id === $user->id ? $user->membershipFor($company) : null;

        return $this->origin === self::ORIGIN_EXCEPTIONAL && $membership !== null && ! $membership->isSuspended();
    }

    public function isDownloadable(): bool
    {
        return in_array($this->status, self::AVAILABLE, true) && $this->expires_at !== null && $this->expires_at->isFuture() && $this->path !== null;
    }

    /** what the UI may show */
    /**
     * ADR-846 : an available archive past its date is expired. ADR-966.25 : an available archive that can no longer show its
     * document provenance is never offered for download — said as « to regenerate », never as « available ».
     */
    private function displayStatus(): string
    {
        if (! in_array($this->status, self::AVAILABLE, true)) {
            return $this->status;
        }
        if (! $this->isDownloadable()) {
            return self::EXPIRED;
        }

        return \App\Modules\Core\DataExport\ArchiveConformity::provenanceUnproven($this->manifest ?? []) ? 'regeneration_required' : $this->status;
    }

    /**
     * ADR-974.8 — the integrity of an available extraction, as known WITHOUT reading its files : damaged (a volume was proven
     * different at a download), unverifiable (published before ADR-974.4 : no digest), published ; null when not available.
     * The one derivation shared by the P2 contract and the closure screen (never a SHA computed to display a list).
     *
     * @param  \Illuminate\Support\Collection<int, CompanyDataExportVolume>|null  $volumes  already loaded, or read here
     */
    public function integrityState(?\Illuminate\Support\Collection $volumes = null): ?string
    {
        if (! in_array($this->status, self::AVAILABLE, true)) {
            return null;
        }
        $volumes ??= $this->volumes()->get();

        return match (true) {
            $volumes->contains(fn ($v) => $v->integrity_failed_at !== null) => 'damaged',
            $volumes->isEmpty() => 'unverifiable',
            default => 'published',
        };
    }

    public function summary(): array
    {
        return [
            'integrity' => $this->integrityState(),
            'id' => $this->id, 'status' => $this->displayStatus(),
            'origin' => $this->origin ?? self::ORIGIN_OWNER, 'missing' => $this->manifest['missing'] ?? [],
            'size_bytes' => $this->size_bytes, 'requested_at' => $this->created_at?->toIso8601String(), 'finished_at' => $this->finished_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(), 'download_count' => $this->download_count,
            'requested_by' => $this->requester ? trim($this->requester->first_name.' '.$this->requester->last_name) : null,
            'files' => isset($this->manifest['detailed_manifest']) ? [] : array_values(array_map(fn ($f) => array_intersect_key($f, array_flip(['path', 'format', 'rows', 'description'])), $this->manifest['files'] ?? [])),
            'exclusions' => $this->manifest['exclusions'] ?? [], 'errors' => $this->manifest['errors'] ?? [], 'error' => $this->status === self::FAILED ? 'generation_failed' : null,
            'recipient' => $this->recipient ? trim($this->recipient->first_name.' '.$this->recipient->last_name) : null,
            // ADR-974.5 : a new attempt after an interruption (never a technical detail)
            'retry' => in_array($this->status, self::IN_PROGRESS, true) && (int) $this->recoveries > 0
                ? ['state' => $this->status === self::RUNNING ? 'running' : 'scheduled', // « in progress » only once a generation holds it
                    'attempt' => (int) $this->recoveries + 1, 'of' => max(1, (int) config('company_lifecycle.export.max_attempts', 3))] : null,
            // ADR-974.4 : a multi-volume extraction lists its downloadable files (never a path) ; its detailed file list is in the index
            'files_total' => $this->manifest['files_total'] ?? count($this->manifest['files'] ?? []),
            'volumes' => isset($this->manifest['detailed_manifest']) && in_array($this->status, self::AVAILABLE, true)
                ? $this->volumes()->get()->map(fn ($v) => ['volume' => $v->role === 'index' ? 'index' : $v->number, 'role' => $v->role, 'size_bytes' => $v->size_bytes, 'sha256' => $v->sha256])->values()->all()
                : [],
        ];
    }

    /**
     * ADR-969.13 — the newest exports of a company, newest first. Each row carries its manifest (tens of KB of JSON) : an
     * ORDER BY over whole rows made MySQL fail with « Out of sort memory » (HTTP 500 on the lifecycle screens) as soon as a
     * few archives existed. Only the ids are sorted by the database ; the (few) rows are then loaded and ordered in PHP.
     *
     * @param  callable(\Illuminate\Database\Eloquent\Builder): mixed|null  $constrain
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function newestFor(int $companyId, int $limit, ?callable $constrain = null, array $with = []): \Illuminate\Support\Collection
    {
        $ids = static::query()->where('company_id', $companyId)->when($constrain, fn ($q) => $constrain($q))
            ->orderByDesc('id')->limit($limit)->pluck('id');

        return $ids->isEmpty() ? collect() : static::with($with)->whereKey($ids)->get()->sortByDesc('id')->values();
    }
}
