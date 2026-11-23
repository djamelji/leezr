<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-873 — an internal announcement (ordinary communication; its read receipts are technical, never « certified »). */
class Announcement extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_announcements';

    protected $fillable = ['company_id', 'title', 'body', 'audience', 'audience_id', 'ack_required', 'status', 'created_by', 'published_at'];

    protected $casts = ['ack_required' => 'boolean', 'published_at' => 'datetime'];
}
