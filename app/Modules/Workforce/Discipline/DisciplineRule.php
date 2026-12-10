<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.84 — an automation rule : facts of these natures, at least `threshold` within `window_days`, from `effective_from`. */
class DisciplineRule extends Model
{
    protected $table = 'workforce_discipline_rules';

    protected $fillable = ['company_id', 'natures', 'threshold', 'window_days', 'effective_from', 'active', 'version', 'updated_by'];

    protected $casts = ['natures' => 'array', 'effective_from' => 'date', 'active' => 'boolean'];
}
