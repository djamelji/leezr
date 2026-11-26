<?php

namespace App\Modules\Workforce\Acts;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Workforce finalisation Lot 1 — a type of act / service performed (a cut, a delivery, a session…), per Company. */
class ActType extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_act_types';

    protected $fillable = ['company_id', 'key', 'name', 'unit', 'description', 'is_active', 'source'];

    protected $casts = ['is_active' => 'boolean'];
}
