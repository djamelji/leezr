<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.81 — the Discipline module settings of a company (its confirmed scale ; advanced : four-eyes validation). */
class DisciplineSettings extends Model
{
    protected $table = 'workforce_discipline_settings';

    protected $fillable = ['company_id', 'scale', 'scale_catalog_version_id', 'scale_confirmed_at', 'scale_confirmed_by', 'four_eyes', 'automation_enabled', 'automation_draft_warning', 'lock_version'];

    protected $casts = ['scale' => 'array', 'scale_confirmed_at' => 'datetime', 'four_eyes' => 'boolean', 'automation_enabled' => 'boolean', 'automation_draft_warning' => 'boolean'];
}
