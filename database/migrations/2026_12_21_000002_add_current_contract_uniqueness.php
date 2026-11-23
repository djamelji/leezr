<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-867 — database-level guarantee of ONE current principal contract per employee (was application-level only):
 * a VIRTUAL generated column `current_employee_key` (= employee_id when is_current, else NULL) with a unique index.
 * Works on MySQL, MariaDB and SQLite. Never modifies data: if historical duplicates exist, the index is NOT created
 * (the application guard stays) and the duplicates are reported for an explicit, reviewed correction.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dupes = DB::table('workforce_employment_contracts')->where('is_current', true)
            ->select('employee_id')->groupBy('employee_id')->havingRaw('COUNT(*) > 1')->pluck('employee_id');

        Schema::table('workforce_employment_contracts', function (Blueprint $table) {
            $table->unsignedBigInteger('current_employee_key')->nullable()
                ->virtualAs('CASE WHEN is_current = 1 THEN employee_id ELSE NULL END'); // VIRTUAL: MySQL forbids STORED on a column with a CASCADE foreign key
        });

        if ($dupes->isNotEmpty()) {
            Log::warning('[ADR-867] current-contract unique index NOT created: employees with several current contracts', ['employee_ids' => $dupes->all()]);

            return;
        }
        Schema::table('workforce_employment_contracts', function (Blueprint $table) {
            $table->unique('current_employee_key', 'wf_contracts_one_current_per_employee');
        });
    }

    public function down(): void
    {
        Schema::table('workforce_employment_contracts', function (Blueprint $table) {
            if ($this->hasIndex('wf_contracts_one_current_per_employee')) {
                $table->dropUnique('wf_contracts_one_current_per_employee');
            }
        });
        Schema::table('workforce_employment_contracts', function (Blueprint $table) {
            $table->dropColumn('current_employee_key');
        });
    }

    private function hasIndex(string $name): bool
    {
        return collect(Schema::getIndexes('workforce_employment_contracts'))->contains(fn ($i) => $i['name'] === $name);
    }
};
