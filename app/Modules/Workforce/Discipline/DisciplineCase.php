<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-962.81 (D5a) — a disciplinary case : the facts it holds (reserved), its path (simplified : a warning or a blame
 * without interview when the catalogue admits it ; interview : dated convocation, interview held with its report), and
 * its exits (abandoned before any engagement → facts released ; closed without sanction → facts dismissed). D5a never
 * pronounces : decision, pronouncement and notification are D5b.
 */
class DisciplineCase extends Model
{
    protected $table = 'workforce_discipline_cases';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ABANDONED = 'abandoned';

    public const STATUS_CLOSED = 'closed_without_sanction';

    public const OPEN = [self::STATUS_DRAFT];

    public const PATHS = ['simplified', 'interview'];

    public const CONVOCATION_MODES = ['hand_delivery_receipt', 'registered_mail'];

    protected $fillable = ['company_id', 'employee_id', 'status', 'path', 'planned_sanction', 'summary', 'convocation_sent_on', 'convocation_mode',
        'interview_on', 'interview_held_on', 'interview_report', 'opened_by', 'closed_at', 'closed_by', 'close_reason', 'lock_version'];

    protected $casts = ['convocation_sent_on' => 'date', 'interview_on' => 'date', 'interview_held_on' => 'date', 'closed_at' => 'datetime'];

    public function engaged(): bool
    {
        return $this->convocation_sent_on !== null;
    }
}
