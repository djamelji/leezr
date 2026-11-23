<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-873 — technical in-app read acknowledgement (timestamped internal trace, no legal value). */
class AnnouncementReceipt extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_announcement_receipts';

    protected $fillable = ['company_id', 'announcement_id', 'employee_id', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];
}
