<?php

namespace App\Modules\Core\Assistant;

use App\Core\Ai\AiGatewayManager;
use App\Core\Ai\AiRequestLog;
use App\Core\Ai\DTOs\AiCapability;
use App\Core\Ai\PlatformAiModule;
use App\Core\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * ADR-872 — the HR assistant on top of the EXISTING AI gateway (no second engine).
 *
 * State: `not_configured` (no active Platform provider or adapter unavailable) · `disabled` (the Company has not
 * enabled it — OFF by default) · `over_budget` (monthly cap reached: clean degradation) · `ready`.
 * Flow: (1) the model PLANS — it may only pick one of the tools the user can call (levels 1-2) or answer directly;
 * (2) Leezr EXECUTES the tool as the user (perimeter, permissions, module), never the model; (3) the tool result is
 * MINIMISED (personal / sensitive keys dropped, names pseudonymised) before it is sent back for the wording; names
 * are restored locally. Level-2 tools only create drafts that a human opens and applies.
 */
final class AssistantService
{
    public const MODULE_KEY = 'workforce.assistant';

    /** Keys never sent to a provider (minimisation, doc 10 §5). */
    private const DROP = ['email', 'phone', 'iban', 'nir', 'ssn', 'birth_date', 'address', 'reason', 'medical', 'note', 'notes', 'latitude', 'longitude', 'salary', 'gross', 'net'];

    public function status(Company $company): array
    {
        $provider = PlatformAiModule::active()->orderByDesc('sort_order')->first();
        $adapter = AiGatewayManager::adapterForCapability(AiCapability::Completion);
        $settings = AiAssistantSetting::query()->where('company_id', $company->id)->first();
        $used = AiRequestLog::query()->where('company_id', $company->id)->where('module_key', self::MODULE_KEY)->where('created_at', '>=', now()->startOfMonth())->count();
        $cap = (int) ($settings?->monthly_request_cap ?? 200);
        $state = match (true) {
            ! $provider || $adapter->key() === 'null' || ! $adapter->isAvailable() => 'not_configured',
            ! $settings?->enabled => 'disabled',
            $used >= $cap => 'over_budget',
            default => 'ready',
        };

        return ['state' => $state, 'provider' => $provider ? ['key' => $provider->provider_key, 'name' => $provider->name] : null,
            'used_this_month' => $used, 'monthly_cap' => $cap, 'orders_suspended' => (bool) ($settings?->orders_suspended)];
    }

    /** Company activation (explicit, provider acknowledged), cap, suspension — audited. */
    public function saveSettings(Company $company, \App\Core\Models\User $admin, array $v, array $status): AiAssistantSetting
    {
        $s = AiAssistantSetting::query()->firstOrNew(['company_id' => $company->id]);
        $s->fill(['enabled' => (bool) $v['enabled'], 'monthly_request_cap' => $v['monthly_request_cap'] ?? ($s->monthly_request_cap ?: 200), 'orders_suspended' => (bool) ($v['orders_suspended'] ?? $s->orders_suspended)]);
        if ($v['enabled'] && ! $s->enabled_at) {
            $s->fill(['enabled_by' => $admin->id, 'enabled_at' => now(), 'provider_acknowledged' => $status['provider']['key'] ?? null]);
        }
        $s->save();
        app(\App\Core\Audit\AuditLogger::class)->logCompany($company->id, 'assistant.settings_changed', 'company', (string) $company->id, ['diffAfter' => $s->only(['enabled', 'monthly_request_cap', 'orders_suspended', 'provider_acknowledged'])]);

        return $s;
    }

    public function ask(Request $request, string $question): array
    {
        $company = $request->attributes->get('company');
        $status = $this->status($company);
        if ($status['state'] !== 'ready') {
            return ['state' => $status['state']];
        }
        $requestId = 'ai_'.Str::lower(Str::random(16));
        $tools = AiToolRegistry::available($request, [1, 2]);
        $adapter = AiGatewayManager::adapterForCapability(AiCapability::Completion);

        $catalog = collect($tools)->map(fn (AiTool $t) => ['name' => $t->name, 'level' => $t->level, 'description' => $t->description, 'args' => $t->args])->values()->all();
        $plan = $this->complete($adapter, $company, $requestId, 'plan', implode("\n", [
            'You are the HR assistant of a company. Reply ONLY with JSON: {"tool": "<name>", "args": {...}} to use ONE tool, or {"answer": "<text>"}.',
            'You may only use these tools (you never write data yourself; level 2 tools prepare a draft that a human reviews):',
            json_encode($catalog, JSON_UNESCAPED_UNICODE),
            'Never give legal advice: explain the configured rules only.',
            'Question: '.Str::limit($question, 1000, ''),
        ]));
        $decision = json_decode(trim((string) preg_replace('/^```(json)?|```$/m', '', $plan)), true) ?: ['answer' => $plan];

        if (empty($decision['tool'])) {
            return ['state' => 'ready', 'answer' => (string) ($decision['answer'] ?? ''), 'tool' => null, 'request_id' => $requestId];
        }
        $call = AiToolRegistry::call($request, (string) $decision['tool'], (array) ($decision['args'] ?? []), 'assistant', [1, 2], $requestId);
        if ($call['status'] !== 'ok') {
            return ['state' => 'ready', 'answer' => null, 'tool' => $decision['tool'], 'refused' => $call['refusal'], 'request_id' => $requestId];
        }
        [$safe, $names] = $this->minimise($call['result']);
        $answer = $this->complete($adapter, $company, $requestId, 'answer', implode("\n", [
            'Answer the question in the user\'s language, briefly, using ONLY this tool result. Do not invent data.',
            'Question: '.Str::limit($question, 1000, ''),
            'Tool '.$decision['tool'].' result: '.json_encode($safe, JSON_UNESCAPED_UNICODE),
        ]));

        return ['state' => 'ready', 'answer' => strtr($answer, $names), 'tool' => $decision['tool'], 'draft_id' => $call['result']['draft_id'] ?? null, 'request_id' => $requestId];
    }

    /** Drop personal / sensitive keys, pseudonymise names; returns [payload, placeholder → real name]. */
    public function minimise(array $data): array
    {
        $names = [];
        $walk = function ($v, $k = null) use (&$walk, &$names) {
            if (is_array($v)) {
                $out = [];
                foreach ($v as $key => $item) {
                    if (is_string($key) && in_array(strtolower($key), self::DROP, true)) {
                        continue;
                    }
                    $out[$key] = $walk($item, $key);
                }

                return $out;
            }
            if (is_string($v) && in_array($k, ['name', 'employee', 'first_name', 'last_name', 'with', 'requester', 'target'], true) && $v !== '') {
                $alias = array_search($v, $names, true) ?: 'Person-'.(count($names) + 1);
                $names[$alias] = $v;

                return $alias;
            }

            return $v;
        };

        return [$walk($data), $names];
    }

    private function complete($adapter, Company $company, string $requestId, string $step, string $prompt): string
    {
        $started = microtime(true);
        try {
            $res = $adapter->complete($prompt, ['max_tokens' => 600]);
            AiRequestLog::query()->create(['provider' => $res->provider ?: $adapter->key(), 'model' => $res->model, 'capability' => 'completion', 'input_tokens' => 0,
                'output_tokens' => $res->tokensUsed, 'latency_ms' => (int) round((microtime(true) - $started) * 1000), 'status' => 'success',
                'company_id' => $company->id, 'module_key' => self::MODULE_KEY, 'metadata' => ['request_id' => $requestId, 'step' => $step]]);

            return $res->text;
        } catch (\Throwable $e) {
            AiRequestLog::query()->create(['provider' => $adapter->key(), 'model' => '', 'capability' => 'completion', 'status' => 'error', 'error_message' => Str::limit($e->getMessage(), 200, ''),
                'company_id' => $company->id, 'module_key' => self::MODULE_KEY, 'metadata' => ['request_id' => $requestId, 'step' => $step]]);
            throw new \DomainException(__('assistant.provider_error'));
        }
    }
}
