<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.82 (D5b1) — decision, pronouncement, notification, additive :
 *  - the case carries the decision project (measure, motivated decision, version) and its optional second approval ;
 *  - a pronounced SANCTION (its own row : antecedents read it), the regulatory versions it used frozen, its notification
 *    (mode, sent date, delivery / receipt date) ;
 *  - the pieces of a case (notified letter, proof of sending, proof of receipt) : scanned, hashed, immutable ;
 *  - the Market rule PROPOSAL `workforce.discipline_procedure_delays` for FR, pending — nothing published.
 */
return new class extends Migration
{
    private const REF = 'Proposition Leezr — Code du travail L1332-2 (2 jours ouvrables au moins, 1 mois au plus après le jour fixé pour l\'entretien), L1332-5 (3 ans) ; à relire (ADR-962.82)';

    public function up(): void
    {
        Schema::table('workforce_discipline_cases', function (Blueprint $t) {
            $t->string('decision_sanction', 50)->nullable()->after('interview_report');
            $t->text('decision_text')->nullable()->after('decision_sanction');
            $t->unsignedInteger('decision_version')->default(0)->after('decision_text');
            $t->unsignedBigInteger('decided_by')->nullable()->after('decision_version');
            $t->timestamp('decided_at')->nullable()->after('decided_by');
            $t->unsignedBigInteger('approved_by')->nullable()->after('decided_at');
            $t->timestamp('approved_at')->nullable()->after('approved_by');
            $t->unsignedInteger('approved_version')->nullable()->after('approved_at');
        });

        Schema::create('workforce_discipline_sanctions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->unsignedBigInteger('employee_id');
            $t->unsignedBigInteger('case_id')->unique();          // one sanction per case : a second pronouncement is refused
            $t->string('code', 50);
            $t->string('label', 100);
            $t->text('decision_text');
            $t->date('pronounced_on');
            $t->unsignedBigInteger('pronounced_by');
            $t->json('regulatory');                               // the rule versions used, frozen
            $t->string('status', 16)->default('pronounced');      // pronounced, notified, cancelled (D5b2)
            $t->string('notification_mode', 32)->nullable();
            $t->date('notified_on')->nullable();                  // sent / handed
            $t->date('received_on')->nullable();                  // delivery / receipt
            $t->unsignedBigInteger('notified_by')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->unsignedBigInteger('cancelled_by')->nullable();
            $t->text('cancel_reason')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'employee_id', 'status'], 'wds_company_employee_status');
        });

        Schema::create('workforce_discipline_case_documents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('case_id');
            $t->string('kind', 24);                               // letter, send_proof, receipt_proof
            $t->string('origin', 12)->default('external');        // external (D5b2 : generated)
            $t->string('path');
            $t->string('name');
            $t->string('mime', 100)->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->char('sha256', 64);
            $t->string('scan_engine', 40)->nullable();
            $t->unsignedBigInteger('uploaded_by');
            $t->timestamp('created_at')->nullable();
            $t->index(['case_id', 'kind'], 'wdcd_case_kind');
        });

        if (Schema::hasTable('market_rule_proposals') && DB::table('markets')->where('key', 'FR')->exists()
            && ! DB::table('market_rule_proposals')->where(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'discipline_procedure_delays'])->whereIn('status', ['pending', 'published'])->exists()
            && ! DB::table('market_rule_sets')->where(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'discipline_procedure_delays'])->exists()) {
            DB::table('market_rule_proposals')->insert(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'discipline_procedure_delays', 'scope' => 'national',
                'value' => json_encode([
                    'interview_after_convocation' => null, // no numeric minimum (≠ unknown)
                    'pronounce_min_after_interview' => ['value' => 2, 'unit' => 'working_day', 'basis' => 'ouvrables'],
                    'pronounce_max_after_interview' => ['value' => 1, 'unit' => 'month'],
                    'antecedent_invocable' => ['value' => 3, 'unit' => 'year'],
                ]),
                'articulation' => null, 'effective_from' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(), 'reference' => self::REF,
                'status' => 'pending', 'proposed_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('market_rule_proposals')) {
            DB::table('market_rule_proposals')->where(['status' => 'pending', 'reference' => self::REF])->delete();
        }
        Schema::dropIfExists('workforce_discipline_case_documents');
        Schema::dropIfExists('workforce_discipline_sanctions');
        Schema::table('workforce_discipline_cases', function (Blueprint $t) {
            $t->dropColumn(['decision_sanction', 'decision_text', 'decision_version', 'decided_by', 'decided_at', 'approved_by', 'approved_at', 'approved_version']);
        });
    }
};
