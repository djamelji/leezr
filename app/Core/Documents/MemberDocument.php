<?php

namespace App\Core\Documents;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemberDocument extends Model
{
    use BelongsToCompany;
    protected $fillable = [
        'company_id',
        'user_id',
        'document_type_id',
        'file_path',
        'file_name',
        'file_size_bytes',
        'mime_type',
        'uploaded_by',
        'expires_at',
        'ocr_text',
        'ai_analysis',
        'ai_insights',
        'ai_suggestions',
        'ai_status',
        // ADR-756 (DMS M0)
        'file_sha256',
        'published_state',
        'document_subject_type',
        'document_subject_id',
    ];

    protected $casts = [
        'file_size_bytes' => 'integer',
        'expires_at' => 'datetime',
        'document_subject_id' => 'integer',
        'ai_analysis' => 'array',
        'ai_insights' => 'array',
        'ai_suggestions' => 'array',
    ];

    public const AI_STATUS_PENDING = 'pending';

    public const AI_STATUS_PROCESSING = 'processing';

    public const AI_STATUS_COMPLETED = 'completed';

    public const AI_STATUS_FAILED = 'failed';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        // M-D.3 (TRM-0) — a type whose content is never extracted (medical notice) keeps no OCR text, whatever the write path
        static::saving(function (self $d) {
            if ($d->ocr_text !== null && ! DocumentType::contentAllowed($d->document_type_id)) {
                $d->ocr_text = null;
            }
        });
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
