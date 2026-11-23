<?php

namespace App\Modules\Core\Automations\Http;

use App\Core\Automation\WorkflowExecutionLog;
use App\Core\Automation\WorkflowRule;
use App\Core\Automation\WorkflowTriggerRegistry;
use App\Core\Automation\WorkflowWebhookSecrets;
use App\Core\Security\BlockedDestinationException;
use App\Core\Security\OutboundUrlGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-437: CRUD for company workflow rules.
 *
 * All queries auto-scoped by BelongsToCompany.
 */
class WorkflowRuleController extends Controller
{
    public function index(): JsonResponse
    {
        $rules = WorkflowRule::with('executionLogs:id,workflow_rule_id,status,created_at')
            ->orderByDesc('updated_at')
            ->get();

        return response()->json([
            'data' => $rules,
            'triggers' => WorkflowTriggerRegistry::all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'trigger_topic' => 'required|string|max:255',
            'trigger_config' => 'nullable|array',
            'conditions' => 'nullable|array',
            'actions' => 'required|array|min:1',
            'enabled' => 'boolean',
            'max_executions_per_day' => 'integer|min:0|max:10000',
            'cooldown_minutes' => 'integer|min:0|max:1440',
        ]);

        $this->assertActions($validated['actions']);
        [$validated['actions'], $secrets] = WorkflowWebhookSecrets::prepare($validated['actions']);
        $rule = WorkflowRule::create($validated);

        return response()->json(['data' => $rule, 'webhook_secrets' => (object) $secrets], 201);
    }

    public function show(WorkflowRule $workflowRule): JsonResponse
    {
        $workflowRule->load('executionLogs');

        return response()->json(['data' => $workflowRule]);
    }

    public function update(Request $request, WorkflowRule $workflowRule): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'trigger_topic' => 'sometimes|string|max:255',
            'trigger_config' => 'nullable|array',
            'conditions' => 'nullable|array',
            'actions' => 'sometimes|array|min:1',
            'enabled' => 'boolean',
            'max_executions_per_day' => 'integer|min:0|max:10000',
            'cooldown_minutes' => 'integer|min:0|max:1440',
        ]);

        $secrets = [];
        if (array_key_exists('actions', $validated)) {
            $this->assertActions($validated['actions']);
            [$validated['actions'], $secrets] = WorkflowWebhookSecrets::prepare($validated['actions'], $workflowRule->actions ?? []);
        }
        $workflowRule->update($validated);

        return response()->json(['data' => $workflowRule->fresh(), 'webhook_secrets' => (object) $secrets]);
    }

    /**
     * ADR-866 — every action is validated by type ; a webhook destination must pass OutboundUrlGuard when it is saved
     * (and again before each call). Unknown action types or webhook config keys are refused.
     */
    private function assertActions(array $actions): void
    {
        $errors = [];
        foreach ($actions as $i => $action) {
            $type = is_array($action) ? ($action['type'] ?? null) : null;
            $config = is_array($action) && is_array($action['config'] ?? null) ? $action['config'] : [];
            if (! in_array($type, ['send_notification', 'webhook', 'log'], true)) {
                $errors["actions.$i.type"] = ['Unknown action type.'];

                continue;
            }
            if ($type !== 'webhook') {
                continue;
            }
            $unknown = array_diff(array_keys($config), ['url', 'rotate_secret', 'secret_hint']);
            if ($unknown !== []) {
                $errors["actions.$i.config"] = ['Unknown webhook settings: '.implode(', ', $unknown).'.'];

                continue;
            }
            $url = $config['url'] ?? null;
            if (! is_string($url) || $url === '' || strlen($url) > 2048) {
                $errors["actions.$i.config.url"] = ['A webhook URL is required.'];

                continue;
            }
            try {
                app(OutboundUrlGuard::class)->check($url);
            } catch (BlockedDestinationException $e) {
                $errors["actions.$i.config.url"] = [$e->getMessage()];
            }
        }
        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    public function destroy(WorkflowRule $workflowRule): JsonResponse
    {
        $workflowRule->delete();

        return response()->json(null, 204);
    }

    /**
     * Execution history for a specific rule.
     */
    public function logs(WorkflowRule $workflowRule): JsonResponse
    {
        $logs = $workflowRule->executionLogs()
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($logs);
    }

    /**
     * Available triggers for the workflow builder.
     */
    public function triggers(): JsonResponse
    {
        return response()->json([
            'data' => WorkflowTriggerRegistry::all(),
        ]);
    }
}
