<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.81 (D5a) — the disciplinary groundwork, additive :
 *  - a fact's date of knowledge is CONFIRMED by a person before it may found a case (the examination of an incident
 *    confirms it ; an automatic detection date is confirmed explicitly) ;
 *  - the Discipline module settings of a company (its confirmed sanction scale, the optional four-eyes validation) ;
 *  - disciplinary cases and their append-only journal (D5a : preparation only — nothing is pronounced) ;
 *  - two Market rule PROPOSALS for FR, pending (owner's decision : « en proposition à relire ») : the sanction catalogue
 *    and the prescription delay. Nothing is published, validated or applied here ; `down()` withdraws only its own
 *    still-pending proposals.
 */
return new class extends Migration
{
    private const REF_SANCTIONS = 'Proposition Leezr — Code du travail L1331-1, L1332-1 à L1332-3, L1232-2 ; à relire (ADR-962.81)';

    private const REF_PRESCRIPTION = 'Proposition Leezr — Code du travail L1332-4 (deux mois à compter de la connaissance des faits) ; à relire (ADR-962.81)';

    public function up(): void
    {
        Schema::table('workforce_discipline_facts', function (Blueprint $t) {
            $t->timestamp('known_on_confirmed_at')->nullable()->after('known_on_origin');
            $t->unsignedBigInteger('known_on_confirmed_by')->nullable()->after('known_on_confirmed_at');
        });

        Schema::create('workforce_discipline_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $t->json('scale')->nullable();                       // [{code, label, enabled}] — codes of the validated catalogue only
            $t->unsignedBigInteger('scale_catalog_version_id')->nullable();
            $t->timestamp('scale_confirmed_at')->nullable();
            $t->unsignedBigInteger('scale_confirmed_by')->nullable();
            $t->boolean('four_eyes')->default(false);            // advanced : a second validator (used by D5b)
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
        });

        Schema::create('workforce_discipline_cases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->unsignedBigInteger('employee_id');
            $t->string('status', 24)->default('draft');          // draft, abandoned, closed_without_sanction (D5b : decided, pronounced, notified)
            $t->string('path', 16);                              // simplified, interview
            $t->string('planned_sanction', 50)->nullable();       // a code of the company scale
            $t->text('summary');                                 // internal grounds
            $t->date('convocation_sent_on')->nullable();         // the act engaging the proceedings on the interview path
            $t->string('convocation_mode', 32)->nullable();
            $t->date('interview_on')->nullable();
            $t->date('interview_held_on')->nullable();
            $t->text('interview_report')->nullable();
            $t->unsignedBigInteger('opened_by');
            $t->timestamp('closed_at')->nullable();
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->text('close_reason')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'employee_id', 'status'], 'wdc_company_employee_status');
        });

        Schema::create('workforce_discipline_case_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('case_id');
            $t->string('event', 40);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['case_id', 'id'], 'wdce_case');
        });

        $this->propose();
    }

    private function propose(): void
    {
        if (! Schema::hasTable('market_rule_proposals') || ! DB::table('markets')->where('key', 'FR')->exists()) {
            return;
        }
        $from = now()->addMonthNoOverflow()->startOfMonth()->toDateString();
        $proposals = [
            'discipline_sanctions' => [['sanctions' => [
                ['code' => 'written_warning', 'kind' => 'sanction', 'name' => 'Avertissement', 'gravity' => 1, 'interview' => 'optional',
                    'notification_modes' => ['hand_delivery_receipt', 'registered_mail'], 'basis' => 'L1332-2 al. 1 : entretien non requis pour un avertissement'],
                ['code' => 'blame', 'kind' => 'sanction', 'name' => 'Blâme', 'gravity' => 2, 'interview' => 'optional',
                    'notification_modes' => ['hand_delivery_receipt', 'registered_mail'], 'basis' => 'L1332-2 al. 1 : sans incidence sur la présence, la fonction, la carrière ou la rémunération — à relire'],
                ['code' => 'suspension', 'kind' => 'sanction', 'name' => 'Mise à pied disciplinaire', 'gravity' => 3, 'interview' => 'required',
                    'notification_modes' => ['hand_delivery_receipt', 'registered_mail'], 'basis' => 'L1332-2 ; durée maximale fixée par le règlement intérieur'],
                ['code' => 'transfer', 'kind' => 'sanction', 'name' => 'Mutation disciplinaire', 'gravity' => 4, 'interview' => 'required',
                    'notification_modes' => ['hand_delivery_receipt', 'registered_mail'], 'basis' => 'L1332-2'],
                ['code' => 'demotion', 'kind' => 'sanction', 'name' => 'Rétrogradation', 'gravity' => 5, 'interview' => 'required',
                    'notification_modes' => ['hand_delivery_receipt', 'registered_mail'], 'basis' => 'L1332-2 ; accord du salarié (modification du contrat)'],
                ['code' => 'dismissal', 'kind' => 'sanction', 'name' => 'Licenciement pour faute', 'gravity' => 6, 'interview' => 'required',
                    'notification_modes' => ['registered_mail'], 'basis' => 'L1232-2, L1232-6'],
                ['code' => 'precautionary_suspension', 'kind' => 'conservatory', 'name' => 'Mise à pied conservatoire', 'gravity' => 0, 'interview' => 'not_applicable',
                    'notification_modes' => ['hand_delivery_receipt', 'registered_mail'], 'basis' => 'L1332-3 : mesure conservatoire, jamais une sanction'],
            ]], self::REF_SANCTIONS],
            'discipline_prescription' => [['value' => 2, 'unit' => 'month'], self::REF_PRESCRIPTION],
        ];
        foreach ($proposals as $key => [$value, $reference]) {
            $exists = DB::table('market_rule_proposals')->where(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $key])->whereIn('status', ['pending', 'published'])->exists()
                || DB::table('market_rule_sets')->where(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $key])->exists();
            if ($exists) {
                continue;
            }
            DB::table('market_rule_proposals')->insert(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $key, 'scope' => 'national',
                'value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'articulation' => null, 'effective_from' => $from, 'reference' => $reference,
                'status' => 'pending', 'proposed_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('market_rule_proposals')) {
            DB::table('market_rule_proposals')->where('status', 'pending')->whereIn('reference', [self::REF_SANCTIONS, self::REF_PRESCRIPTION])->delete();
        }
        Schema::dropIfExists('workforce_discipline_case_events');
        Schema::dropIfExists('workforce_discipline_cases');
        Schema::dropIfExists('workforce_discipline_settings');
        Schema::table('workforce_discipline_facts', function (Blueprint $t) {
            $t->dropColumn(['known_on_confirmed_at', 'known_on_confirmed_by']);
        });
    }
};
