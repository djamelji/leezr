<?php

namespace App\Modules\Workforce\Discipline\Http;

use App\Core\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Discipline\DisciplineAutomation;
use App\Modules\Workforce\Discipline\DisciplineAutomationSettings;
use App\Modules\Workforce\Discipline\DisciplineRule;
use App\Modules\Workforce\Discipline\DisciplineSanctions;
use App\Modules\Workforce\Discipline\DisciplineSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-962.84 (D6) — the automation settings of the Discipline module : off by default, rules versioned, impact preview. */
class DisciplineAutomationController extends Controller
{
    public function __construct(private readonly DisciplineAutomationSettings $settings) {}

    public function show(Request $request): JsonResponse
    {
        abort_unless(DisciplineAccess::canSettings($request), 403);
        $company = $request->attributes->get('company');
        $s = DisciplineSettings::query()->where('company_id', $company->id)->first();
        $scale = DisciplineSanctions::scale($company);

        return response()->json([
            'enabled' => (bool) ($s?->automation_enabled ?? false),
            'draft_warning' => (bool) ($s?->automation_draft_warning ?? false),
            'scale_ready' => $scale !== [],
            'warning_available' => collect($scale)->contains('code', DisciplineAutomation::WARNING),
            'natures' => array_map(fn ($n) => ['code' => $n, 'label' => WorkIncidentController::natureLabel($n)], DisciplineAutomation::natures()),
            'rules' => DisciplineRule::query()->where('company_id', $company->id)->orderBy('id')->get()->map(fn (DisciplineRule $r) => [
                'id' => $r->id, 'natures' => $r->natures, 'threshold' => $r->threshold, 'window_days' => $r->window_days,
                'effective_from' => $r->effective_from->toDateString(), 'active' => $r->active, 'version' => $r->version])->values(),
        ]);
    }

    public function switches(Request $request): JsonResponse
    {
        abort_unless(DisciplineAccess::canSettings($request), 403);
        $company = $request->attributes->get('company');
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'draft_warning' => ['required', 'boolean']]);
        $this->settings->switches($company, (bool) $data['enabled'], (bool) $data['draft_warning'], $request->user()->id);
        app(AuditLogger::class)->logCompany((int) $company->id, 'workforce.discipline_automation_saved', 'discipline_settings', (string) $company->id, ['metadata' => $data]);
        if ($data['enabled']) {
            app(DisciplineAutomation::class)->evaluate($company);
        }

        return $this->show($request);
    }

    public function saveRule(Request $request, ?int $id = null): JsonResponse
    {
        abort_unless(DisciplineAccess::canSettings($request), 403);
        $company = $request->attributes->get('company');
        $rule = $this->settings->storeRule($company, $id, $this->ruleInput($request) + $request->validate(['active' => ['required', 'boolean']]), $request->user()->id);
        app(AuditLogger::class)->logCompany((int) $company->id, 'workforce.discipline_rule_saved', 'discipline_rule', (string) $rule->id,
            ['metadata' => ['version' => $rule->version, 'natures' => $rule->natures, 'threshold' => $rule->threshold, 'window_days' => $rule->window_days, 'active' => $rule->active]]);
        app(DisciplineAutomation::class)->evaluate($company);

        return $this->show($request);
    }

    public function preview(Request $request): JsonResponse
    {
        abort_unless(DisciplineAccess::canSettings($request), 403);
        $d = $this->ruleInput($request);

        return response()->json(app(DisciplineAutomation::class)->preview($request->attributes->get('company'), $d['natures'], (int) $d['threshold'], (int) $d['window_days'], $d['effective_from']));
    }

    private function ruleInput(Request $request): array
    {
        return $request->validate([
            'natures' => ['required', 'array', 'min:1', 'max:20'], 'natures.*' => ['string', 'max:80'],
            'threshold' => ['required', 'integer', 'min:2', 'max:50'], 'window_days' => ['required', 'integer', 'min:1', 'max:366'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ]);
    }
}
