<?php

namespace App\Modules\Core\Assistant;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * ADR-872 — standing orders (level 3): an administrator pre-authorises ONE deterministic, non-sensitive tool with a
 * cap per run. A run acts AS the administrator who created it (rights re-checked: losing the right stops the order),
 * never when the Company suspended its AI, never beyond the cap, journaled as channel `order`.
 */
final class StandingOrderService
{
    public function create(Request $request, string $tool, int $max): AiStandingOrder
    {
        $t = AiToolRegistry::get($tool);
        if (! $t || $t->level !== 3) {
            throw ValidationException::withMessages(['tool' => __('assistant.not_automatable')]);
        }
        if ($t->permission && ! $request->user()->hasCompanyPermission($request->attributes->get('company'), $t->permission)) {
            throw ValidationException::withMessages(['tool' => __('assistant.beyond_rights')]);
        }
        $o = AiStandingOrder::query()->create(['company_id' => $request->attributes->get('company_id'), 'tool' => $tool, 'schedule' => 'weekly_monday', 'max_actions' => $max, 'status' => 'active', 'created_by' => $request->user()->id]);
        app(AuditLogger::class)->logCompany($o->company_id, 'assistant.order_created', 'ai_standing_order', (string) $o->id, ['diffAfter' => ['tool' => $tool, 'max' => $max]]);

        return $o;
    }

    /** Runs due orders (weekly on Monday unless forced). Returns the number of orders executed. */
    public function runDue(bool $force = false): int
    {
        if (! $force && ! now()->isMonday()) {
            return 0;
        }
        $ran = 0;
        foreach (AiStandingOrder::query()->withoutGlobalScopes()->where('status', 'active')->get() as $o) {
            $settings = AiAssistantSetting::query()->withoutGlobalScopes()->where('company_id', $o->company_id)->get()->first();
            $company = Company::query()->where('id', $o->company_id)->first();
            $actor = $o->created_by ? User::query()->where('id', $o->created_by)->first() : null;
            if (! $company || \App\Core\Billing\Closure\ContractClosureService::pausesOperations($company) || ! $settings?->enabled || $settings->orders_suspended || ! $actor || ! $actor->isMemberOf($company)
                || ($o->last_run_at && $o->last_run_at->gt(now()->subDays(6)) && ! $force)) {
                continue;
            }
            \App\Core\Tenancy\CompanyContext::runFor($company, function () use ($o, $company, $actor, &$ran) {
                $request = Request::create('/internal/ai-order', 'POST');
                $request->setUserResolver(fn () => $actor);
                $request->attributes->set('company', $company);
                $request->attributes->set('company_id', $company->id);
                $request->attributes->set('ai_origin', 'ai:order:'.$o->id);
                $res = AiToolRegistry::call($request, $o->tool, ['max' => $o->max_actions], 'order', [3], 'order_'.$o->id.'_'.now()->format('YmdHi'));
                $o->forceFill(['last_run_at' => now(), 'last_count' => (int) ($res['result']['reminded'] ?? 0)])->save();
                $ran++;
            });
        }

        return $ran;
    }
}
