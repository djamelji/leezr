<?php

namespace Tests\Feature;

use App\Core\DataExport\CompanyDataExport;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-6 (ADR-966) — integrations, assistant, module decisions, support, automation rules, agreement evidence, act types :
 * really in the archive ; never a credential, an API key, a webhook secret nor a secret in a URL, the content of an
 * assistant draft, a Platform internal support note or agent, an execution counter, nor a twin's row.
 */
class DataExtractOtherModulesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));
        app()->setLocale('fr');
        $this->company = $this->seedCompany('Intégrée', 'EXP');
        $this->seedCompany('Jumelle', 'TWIN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedCompany(string $name, string $m): Company
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $c = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $hr = User::factory()->create(['first_name' => "Rita $m", 'last_name' => 'RH']);
        DB::table('memberships')->insert(['user_id' => $hr->id, 'company_id' => $c->id, 'role' => 'owner'] + $at);
        DB::table('api_clients')->insert(['company_id' => $c->id, 'name' => "ERP $m", 'scopes' => json_encode(['employees.read']), 'created_by' => $hr->id] + $at);
        $conn = DB::table('integration_connections')->insertGetId(['company_id' => $c->id, 'provider_key' => 'payfit', 'label' => "Paie $m", 'credentials' => "CREDENTIAL-$m",
            'settings' => json_encode(['api_token' => "SETTING-TOKEN-$m"])] + $at);
        DB::table('integration_external_ids')->insert(['company_id' => $c->id, 'integration_connection_id' => $conn, 'resource_type' => 'employee', 'resource_id' => 1,
            'external_id' => "EXT-$m", 'last_synced_hash' => "SYNCHASH-$m"] + $at);
        DB::table('webhook_subscriptions')->insert(['company_id' => $c->id, 'url' => "https://hook:URLPASS-$m@HOSTSECRET-$m.example.test/services/PATHSECRET-$m?token=URLTOKEN-$m#frag", 'events' => json_encode(['employee.created']),
            'secret' => "WEBHOOK-SECRET-$m"] + $at);
        DB::table('ai_assistant_settings')->insert(['company_id' => $c->id, 'enabled' => true, 'monthly_request_cap' => 500] + $at);
        DB::table('ai_standing_orders')->insert(['company_id' => $c->id, 'tool' => "relance_$m"] + $at);
        DB::table('ai_drafts')->insert(['company_id' => $c->id, 'user_id' => $hr->id, 'tool' => 'letter', 'kind' => 'warning', 'payload' => json_encode(['text' => "DRAFT-CONTENT-$m"]), 'origin' => 'chat'] + $at);
        $field = DB::table('field_definitions')->insertGetId(['company_id' => $c->id, 'code' => "badge_$m", 'scope' => 'company_user', 'label' => 'Badge', 'type' => 'string'] + $at);
        DB::table('company_module_field_mappings')->insert(['company_id' => $c->id, 'module_key' => 'workforce', 'need_key' => 'badge', 'field_definition_id' => $field, 'confirmed_at' => now()] + $at);
        DB::table('module_contribution_decisions')->insert(['company_id' => $c->id, 'module_key' => 'workforce', 'ref' => "req-$m", 'version' => 1, 'decision' => 'accepted'] + $at);
        $ticket = DB::table('support_tickets')->insertGetId(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'company_id' => $c->id, 'created_by_user_id' => $hr->id, 'subject' => "Question $m",
            'assigned_to_platform_user_id' => null] + $at);
        DB::table('support_messages')->insert([
            ['message_uuid' => (string) \Illuminate\Support\Str::uuid(), 'ticket_id' => $ticket, 'sender_type' => 'company_user', 'sender_id' => $hr->id, 'body' => "Bonjour $m", 'is_internal' => false, 'created_at' => now()],
            ['message_uuid' => (string) \Illuminate\Support\Str::uuid(), 'ticket_id' => $ticket, 'sender_type' => 'platform_admin', 'sender_id' => 1, 'body' => "Réponse $m", 'is_internal' => false, 'created_at' => now()],
            ['message_uuid' => (string) \Illuminate\Support\Str::uuid(), 'ticket_id' => $ticket, 'sender_type' => 'platform_admin', 'sender_id' => 1, 'body' => "INTERNAL-NOTE-$m", 'is_internal' => true, 'created_at' => now()],
        ]);
        DB::table('workflow_rules')->insert(['company_id' => $c->id, 'name' => "Règle $m", 'trigger_topic' => 'employee.created', 'actions' => json_encode([['type' => 'notify']]),
            'executions_today' => 987654] + $at);
        DB::table('company_convention_evidence')->insert(['company_id' => $c->id, 'source' => 'sirene', 'identifier' => "SIRET-$m", 'declared_idcc' => json_encode(['16']), 'fetched_at' => now()] + $at);
        DB::table('workforce_act_types')->insert(['company_id' => $c->id, 'key' => "livraison_$m", 'name' => "Livraison $m"] + $at);

        return $c;
    }

    /** @return array<string, string> */
    private function archive(): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => (DB::table('memberships')->where('company_id', $this->company->id)->where('role', 'owner')->value('user_id')
            ?? tap(User::factory()->create(), fn ($u) => $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'owner']))->id)]); // the recipient is the owner (ADR-966.10)
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        \Tests\Support\ExtractContract::assertConforms($out); // P1c-3 bis : the contract v2 on every archive built

        return $out;
    }

    /** @return list<array<string, string>> */
    private function rows(string $csv): array
    {
        $lines = array_map(fn ($l) => str_getcsv($l, ';'), array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))));
        $head = array_shift($lines);

        return array_map(fn ($l) => array_combine($head, $l), $lines);
    }

    public function test_other_modules_are_really_exported(): void
    {
        $f = $this->archive();
        $this->assertSame('ERP EXP', $this->rows($f['settings/integrations/api_clients.csv'])[0]['Libellé']);
        $this->assertSame(['payfit', 'Paie EXP', ''], array_values(array_intersect_key($this->rows($f['settings/integrations/connections.csv'])[0], array_flip(['Fournisseur', 'Libellé', 'Réglages (JSON)']))));
        $this->assertSame('EXT-EXP', $this->rows($f['settings/integrations/external_ids.csv'])[0]['Identifiant externe']);
        $this->assertSame('["employee.created"]', $this->rows($f['settings/integrations/webhooks.csv'])[0]['Événements (JSON)']);
        $this->assertSame('500', $this->rows($f['settings/integrations/assistant_settings.csv'])[0]['Plafond mensuel de requêtes']);
        $this->assertSame(['letter', 'Rita EXP RH'], [$this->rows($f['settings/integrations/assistant_drafts.csv'])[0]['Outil'], $this->rows($f['settings/integrations/assistant_drafts.csv'])[0]['Auteur']]);
        $this->assertSame('badge_EXP', $this->rows($f['settings/modules/field_mappings.csv'])[0]['Champ']);
        $this->assertSame('accepted', $this->rows($f['settings/modules/contribution_decisions.csv'])[0]['Décision']);
        $this->assertSame('Question EXP', $this->rows($f['support/tickets.csv'])[0]['Intitulé']);
        $this->assertSame([['Rita EXP RH', 'Bonjour EXP'], ['Leezr support', 'Réponse EXP']], array_map(fn ($r) => [$r['Expéditeur'], $r['Contenu']], $this->rows($f['support/messages.csv'])));
        $this->assertSame('Règle EXP', $this->rows($f['settings/workflows.csv'])[0]['Libellé']);
        $this->assertSame('SIRET-EXP', $this->rows($f['workforce/organisation/convention_evidence.csv'])[0]['Identifiant']);
        $this->assertSame('Livraison EXP', $this->rows($f['workforce/organisation/act_types.csv'])[0]['Libellé']);

        $m = json_decode($f['manifest.json'], true);
        \Tests\Support\ExtractContract::assertExcluded($m, 'unclassified_keys', 'integration_connections.settings', 'api_token');
        \Tests\Support\ExtractContract::assertExcluded($m, 'assistant_drafts', '1 ');
    }

    public function test_never_a_secret_a_draft_content_an_internal_note_a_counter_or_the_twin(): void
    {
        $all = \Tests\Support\ArchiveText::of($this->archive());
        foreach (['CREDENTIAL-EXP', 'SETTING-TOKEN', 'SYNCHASH', 'URLPASS', 'URLTOKEN', 'HOSTSECRET', 'PATHSECRET', 'frag', 'WEBHOOK-SECRET', 'DRAFT-CONTENT', 'INTERNAL-NOTE', '987654', 'TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }
}
