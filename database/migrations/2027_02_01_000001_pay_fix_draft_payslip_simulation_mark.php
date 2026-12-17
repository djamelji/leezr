<?php

use Database\Seeders\PayslipDraftTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PAY-FIX-DRAFT — the SYSTEM draft payslip template (payslip_draft_fr) carries the simulation mark
 * « BROUILLON — SIMULATION — NON VALABLE POUR UNE PAIE RÉELLE » and lists what was NOT valued for lack of a rule.
 * The seeder is idempotent (skips an existing template) : an existing system template is brought to the new body here.
 * Company copies are never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('document_templates')) {
            return;
        }
        DB::table('document_templates')->whereNull('company_id')->where('code', 'payslip_draft_fr')->update([
            'body_html' => PayslipDraftTemplateSeeder::bodyHtml(),
            'header_html' => PayslipDraftTemplateSeeder::headerHtml(),
            'footer_html' => PayslipDraftTemplateSeeder::footerHtml(),
            'variables_schema' => json_encode(PayslipDraftTemplateSeeder::variablesSchema()),
            'version' => DB::raw('version + 1'),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // forward only : the previous body is not restored (the simulation mark must not disappear)
    }
};
