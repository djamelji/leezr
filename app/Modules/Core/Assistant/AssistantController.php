<?php

namespace App\Modules\Core\Assistant;

use App\Core\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** ADR-872 — assistant status / ask (any member: tools filter by rights), drafts, settings & standing orders (integrations.manage). */
class AssistantController extends Controller
{
    public function __construct(private readonly AssistantService $assistant, private readonly StandingOrderService $orders) {}

    public function status(Request $request): JsonResponse
    {
        if (! \App\Core\System\SchemaGate::ready('assistant')) { // ADR-889
            return \App\Core\System\SchemaGate::pendingResponse('assistant');
        }
        $company = $request->attributes->get('company');

        return response()->json($this->assistant->status($company) + ['tools' => collect(AiToolRegistry::available($request, [1, 2]))->map(fn ($t) => ['name' => $t->name, 'level' => $t->level, 'description' => $t->description])->values()]);
    }

    public function ask(Request $request): JsonResponse
    {
        $v = $request->validate(['question' => 'required|string|max:1000']);
        $request->attributes->set('ai_origin', 'ai:assistant');
        try {
            return response()->json($this->assistant->ask($request, $v['question']));
        } catch (\DomainException $e) {
            return response()->json(['state' => 'error', 'message' => $e->getMessage()], 502);
        }
    }

    public function drafts(Request $request): JsonResponse
    {
        return response()->json(['drafts' => AiDraft::query()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)
            ->orderByDesc('id')->limit(20)->get(['id', 'tool', 'kind', 'payload', 'status', 'origin', 'created_at'])]);
    }

    public function discard(Request $request, int $id): JsonResponse
    {
        $d = AiDraft::query()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->where('id', $id)->firstOrFail();
        $d->update(['status' => 'discarded']);

        return response()->json(['ok' => true]);
    }

    // ── settings (integrations.manage) ──────────────────────────────────

    public function settings(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        return response()->json($this->assistant->status($company) + [
            'orders' => AiStandingOrder::query()->where('company_id', $company->id)->get(['id', 'tool', 'schedule', 'max_actions', 'status', 'last_run_at', 'last_count']),
            'automatable' => collect(AiToolRegistry::all())->filter(fn ($t) => $t->level === 3)->map(fn ($t) => ['name' => $t->name, 'description' => $t->description])->values(),
            'recent_calls' => AiToolCall::query()->where('company_id', $company->id)->orderByDesc('id')->limit(20)->get(['channel', 'tool', 'level', 'status', 'refusal', 'created_at']),
        ]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $v = $request->validate(['enabled' => 'required|boolean', 'monthly_request_cap' => 'nullable|integer|min:0|max:'.(int) config('ai.assistant_max_monthly', 2000), 'orders_suspended' => 'nullable|boolean']);
        $status = $this->assistant->status($company);
        if ($v['enabled'] && $status['state'] === 'not_configured') {
            return response()->json(['message' => __('assistant.not_configured'), 'errors' => ['enabled' => [__('assistant.not_configured')]]], 422);
        }
        $this->assistant->saveSettings($company, $request->user(), $v, $status);

        return response()->json($this->assistant->status($company));
    }

    public function createOrder(Request $request): JsonResponse
    {
        $v = $request->validate(['tool' => 'required|string', 'max_actions' => 'required|integer|min:1|max:100']);

        return response()->json(['order' => $this->orders->create($request, $v['tool'], (int) $v['max_actions'])], 201);
    }

    public function setOrder(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['status' => 'required|in:active,paused']);
        $o = AiStandingOrder::query()->where('company_id', $request->attributes->get('company_id'))->where('id', $id)->firstOrFail();
        $o->update(['status' => $v['status']]);

        return response()->json(['order' => $o->only(['id', 'status'])]);
    }
}
