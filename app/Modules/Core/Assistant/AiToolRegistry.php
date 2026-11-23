<?php

namespace App\Modules\Core\Assistant;

use App\Core\Modules\ModuleGate;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * ADR-872 — the single registry of AI tools. A call is refused unless: the tool exists, its level is allowed for the
 * channel (assistant / MCP: 1-2 ; standing order: 3 only), its module is active, the acting user holds its
 * permission (tools read through the existing read models and perimeter helpers, so a manager never sees beyond his
 * perimeter). Every call — allowed or refused — is journaled in `ai_tool_calls`.
 * Actions that ALWAYS need a human (publishing a planning, deciding leave / timesheets / expenses, rights, hiring,
 * exits, contracts, payroll, certified communication, financial impact) are NOT tools at all.
 */
final class AiToolRegistry
{
    /** @var array<string, AiTool> */
    private static array $tools = [];

    public const EXCLUDED_FROM_AUTOMATION = ['planning.publish', 'leave.decide', 'timesheet.decide', 'expense.decide', 'roles.change', 'employee.hire', 'employee.exit', 'contract.sign', 'payroll.send', 'comms.certified'];

    public static function register(AiTool $tool): void
    {
        if ($tool->level === 3 && $tool->sensitive) {
            throw new \LogicException("A sensitive tool cannot be automated (level 3): {$tool->name}");
        }
        if (in_array($tool->name, self::EXCLUDED_FROM_AUTOMATION, true)) {
            throw new \LogicException("This action always needs a human and cannot be an AI tool: {$tool->name}");
        }
        self::$tools[$tool->name] = $tool;
    }

    public static function get(string $name): ?AiTool
    {
        return self::$tools[$name] ?? null;
    }

    /** Tools the acting user may call on a channel (for the planner prompt / MCP tools/list). */
    public static function available(Request $request, array $levels): array
    {
        $company = $request->attributes->get('company');

        return array_values(array_filter(self::$tools, fn (AiTool $t) => in_array($t->level, $levels, true) && self::allowed($request, $t) === null && ModuleGate::isActive($company, $t->module)));
    }

    /** @return array{status: string, result?: array, refusal?: string} */
    public static function call(Request $request, string $name, array $args, string $channel, array $levels, ?string $requestId = null): array
    {
        $started = microtime(true);
        $tool = self::get($name);
        $company = $request->attributes->get('company');
        $refusal = match (true) {
            ! $tool => 'unknown_tool',
            ! in_array($tool->level, $levels, true) => 'level_not_allowed_on_channel',
            ! ModuleGate::isActive($company, $tool->module) => 'module_inactive',
            default => self::allowed($request, $tool),
        };
        $out = $refusal ? ['status' => 'refused', 'refusal' => $refusal] : null;
        if (! $out) {
            try {
                $out = ['status' => 'ok', 'result' => ($tool->handler)($request, $args)];
            } catch (\DomainException|\Illuminate\Validation\ValidationException $e) {
                $out = ['status' => 'refused', 'refusal' => Str::limit($e->getMessage(), 120, '')];
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                $out = ['status' => 'refused', 'refusal' => 'not_found_in_your_perimeter'];
            }
        }
        AiToolCall::query()->create(['company_id' => $company->id, 'user_id' => $request->user()?->id, 'api_client_id' => $request->attributes->get('api_client')?->id,
            'channel' => $channel, 'request_id' => $requestId ?? 'req_'.Str::lower(Str::random(16)), 'tool' => $name, 'level' => $tool?->level ?? 0,
            'status' => $out['status'], 'refusal' => $out['refusal'] ?? null, 'duration_ms' => (int) round((microtime(true) - $started) * 1000), 'created_at' => now()]);

        return $out;
    }

    private static function allowed(Request $request, AiTool $t): ?string
    {
        if ($t->permission === null) {
            return null;
        }

        return $request->user()?->hasCompanyPermission($request->attributes->get('company'), $t->permission) ? null : 'permission_missing';
    }

    /** @return AiTool[] */
    public static function all(): array
    {
        return array_values(self::$tools);
    }

    public static function reset(): void
    {
        self::$tools = [];
    }
}
