<?php

use App\Core\Jobdomains\Jobdomain;
use App\Modules\Platform\Jobdomains\JobdomainRoles;
use Illuminate\Database\Migrations\Migration;

/**
 * MF-5 — proposes each trade's roles from its existing job functions and access roles (Platform configuration only ; no
 * company data). A link found by key stays « proposed » until Platform confirms it in the studio. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = app(JobdomainRoles::class);
        foreach (Jobdomain::all() as $jd) {
            $roles->backfill($jd);
        }
    }

    public function down(): void
    {
        // the roles table itself is dropped by the previous migration's down()
    }
};
