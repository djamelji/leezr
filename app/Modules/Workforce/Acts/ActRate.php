<?php

namespace App\Modules\Workforce\Acts;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Workforce finalisation Lot 1 — a DATED rate of an act type (company, position or person), in a currency. */
class ActRate extends Model
{
    use BelongsToCompany;

    public const SCOPES = ['company', 'job_role', 'employee'];

    protected $table = 'workforce_act_rates';

    protected $fillable = ['company_id', 'act_type_id', 'scope', 'scope_id', 'amount_cents', 'currency', 'effective_from', 'effective_to', 'reason', 'created_by'];

    protected $casts = ['amount_cents' => 'integer', 'effective_from' => 'date', 'effective_to' => 'date'];
}
