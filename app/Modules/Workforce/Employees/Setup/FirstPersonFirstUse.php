<?php

namespace App\Modules\Workforce\Employees\Setup;

use App\Core\Models\Company;
use App\Core\Modules\Setup\ModuleFirstUse;
use Illuminate\Support\Facades\DB;

/** ADR-962.7 (H2) — Workforce : the first person added to the company's staff. */
final class FirstPersonFirstUse implements ModuleFirstUse
{
    public function key(): string
    {
        return 'first_person';
    }

    public function done(Company $company): bool
    {
        return DB::table('workforce_employees')->where('company_id', $company->id)->exists();
    }

    public function to(): array
    {
        return ['name' => 'company-people', 'query' => ['action' => 'create']];
    }

    public function permission(): string
    {
        return 'workforce.manage';
    }
}
