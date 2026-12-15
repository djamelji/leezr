<?php

namespace Tests\Feature;

use App\Core\Ai\AiGatewayManager;
use App\Core\Ai\AiRequestLog;
use App\Core\Ai\Contracts\AiProviderAdapter;
use App\Core\Ai\DTOs\AiCapability;
use App\Core\Ai\DTOs\AiHealthResult;
use App\Core\Ai\DTOs\AiResponse;
use App\Core\Ai\PlatformAiModule;
use App\Core\Documents\DocumentTemplate;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MF-5 (plan §7) — the template review assistant : it reviews the draft on screen with the fields shown by their
 * human label (never a value), returns bounded suggestions, never edits the template, logs the AI request, and says
 * plainly when no provider is available. Fictitious template only.
 */
class Mf5TemplateReviewAssistantTest extends TestCase
{
    use RefreshDatabase;

    public string $lastPrompt = '';

    private function operator(): PlatformUser
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $role = PlatformRole::create(['key' => 'tpl_admin', 'name' => 'Tpl admin']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['manage_jobdomains'])->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => 'Tpl', 'last_name' => 'Op', 'email' => 'tpl@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function template(): DocumentTemplate
    {
        return DocumentTemplate::create(['code' => 'contract_fiction_1', 'name' => 'CDI Livreur (fiction)', 'subject_type' => 'contract', 'company_id' => null,
            'body_html' => '<p>Saved body</p>', 'variables_schema' => [], 'version' => 1, 'is_active' => true, 'metadata' => ['status' => 'draft']]);
    }

    private function fakeProvider(string $answer): void
    {
        $test = $this;
        $fake = new class($answer, $test) implements AiProviderAdapter
        {
            public function __construct(private string $answer, private $test) {}

            public function key(): string { return 'fake'; }

            public function capabilities(): array { return [AiCapability::Completion]; }

            public function isAvailable(): bool { return true; }

            public function healthCheck(): AiHealthResult { return new AiHealthResult('healthy'); }

            public function complete(string $prompt, array $options = []): AiResponse
            {
                $this->test->lastPrompt = $prompt;

                return new AiResponse(text: $this->answer, tokensUsed: 42, model: 'fake-1', provider: 'fake');
            }

            public function vision(string $imagePath, string $prompt, array $options = []): AiResponse { return new AiResponse(text: ''); }

            public function extractText(string $imagePath, array $options = []): AiResponse { return new AiResponse(text: ''); }
        };
        app(AiGatewayManager::class)->extend('fake', fn () => $fake);
        PlatformAiModule::create(['provider_key' => 'fake', 'name' => 'Fake', 'is_installed' => true, 'is_active' => true, 'sort_order' => 99]);
    }

    public function test_reviews_the_draft_with_field_labels_and_returns_bounded_suggestions_without_editing(): void
    {
        $admin = $this->operator();
        $tpl = $this->template();
        $this->fakeProvider("Voici mes remarques :\n".json_encode([
            ['kind' => 'missing', 'title' => 'Période d\'essai', 'detail' => 'À vérifier : la durée de la période d\'essai n\'apparaît pas.', 'proposed_text' => 'La période d\'essai est fixée à [Durée].'],
            ['kind' => 'invented_kind', 'title' => '<b>Rémunération</b>', 'detail' => 'Préciser la périodicité.', 'proposed_text' => 'null'],
            ['title' => ''],
        ]));

        $res = $this->actingAs($admin, 'platform')->postJson("/api/platform/contract-templates/{$tpl->id}/review", [
            'body_html' => '<p>Le salarié {{ employee.full_name }} est engagé.</p><script>alert(1)</script>',
            'field_labels' => ['employee.full_name' => 'Nom du salarié'],
        ])->assertOk()->json('data');

        $this->assertCount(2, $res, 'malformed items are dropped');
        $this->assertSame('missing', $res[0]['kind']);
        $this->assertSame('wording', $res[1]['kind'], 'an unknown kind falls back to wording');
        $this->assertSame('Rémunération', $res[1]['title'], 'no markup reaches the editor');
        $this->assertNull($res[1]['proposed_text']);
        $this->assertStringContainsString('[Nom du salarié]', $this->lastPrompt, 'fields are sent by their human label');
        $this->assertStringNotContainsString('{{', $this->lastPrompt);
        $this->assertStringNotContainsString('alert(1)', $this->lastPrompt, 'the draft is sanitised first');
        $this->assertSame('<p>Saved body</p>', $tpl->fresh()->body_html, 'the assistant never edits the template');
        $this->assertTrue(AiRequestLog::query()->where('module_key', 'documents.template_review')->where('status', 'success')->exists());
    }

    public function test_says_plainly_when_no_provider_is_available(): void
    {
        $admin = $this->operator();
        $tpl = $this->template();

        $this->actingAs($admin, 'platform')->getJson('/api/platform/contract-templates/review-status')->assertOk()->assertJson(['available' => false]);
        $this->actingAs($admin, 'platform')->postJson("/api/platform/contract-templates/{$tpl->id}/review", ['body_html' => '<p>x</p>'])
            ->assertStatus(503)->assertJson(['message' => __('The review assistant is not available.')]);
    }
}
