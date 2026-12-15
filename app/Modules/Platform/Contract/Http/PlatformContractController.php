<?php

namespace App\Modules\Platform\Contract\Http;

use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\Services\DocumentPdfGenerator;
use App\Core\Documents\Services\DocumentVariableResolver;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * W-CONTRACT-3B (ADR-650) — administration PLATFORM du catalogue de modèles de contrat.
 *
 * Réutilise `DocumentTemplate` + `ContractTemplateService` (aucun moteur parallèle). Gouvernance :
 * la publication TECHNIQUE est distincte de la VALIDATION JURIDIQUE (deux actions, deux champs) —
 * une publication n'accorde jamais « validé juridiquement ». Gated par `manage_jobdomains`
 * (permission Platform réelle, pas de superadmin implicite). N'expose pas les contrats des Companies.
 */
class PlatformContractController extends Controller implements HasMiddleware
{
    /** MF-5 realtime : a successful template change refreshes the open trade studios (their libraries and role sheets). */
    public static function middleware(): array
    {
        return [new Middleware(function (Request $request, \Closure $next) {
            $response = $next($request);
            if (! $request->isMethodSafe() && $response->isSuccessful() && ! $request->routeIs('*preview*')) {
                \App\Modules\Platform\Jobdomains\JobdomainRoles::broadcast(null, 'contract_template_changed');
            }

            return $response;
        }, except: ['index', 'show', 'variables', 'previewPdf'])];
    }

    private function actorId(Request $request): int
    {
        return $request->user()?->id ?? 0;
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => ContractTemplateService::platformList([
            'market_key' => $request->query('market_key'),
            'jobdomain_key' => $request->query('jobdomain_key'),
            'contract_type' => $request->query('contract_type'),
            'status' => $request->query('status'),
        ])]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $t = DocumentTemplate::whereNull('company_id')->where('subject_type', 'contract')->findOrFail($id);

        return response()->json(array_merge(ContractTemplateService::present($t), [
            'body_html' => $t->body_html, 'header_html' => $t->header_html, 'footer_html' => $t->footer_html,
        ]));
    }

    public function variables(): JsonResponse
    {
        return response()->json(['data' => DocumentVariableResolver::availableVariables('contract')]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contract_type' => 'nullable|string|max:50',
            'market_key' => 'nullable|string|max:10',
            'jobdomain_key' => 'nullable|string|max:50',
            'body_html' => 'nullable|string',
            'effective_date' => 'nullable|date',
            'jurisdiction' => 'nullable|string|max:100',
            // ADR-934 — the smart contract of a job function : functions served, contract types covered, requirements per type
            'function_keys' => 'sometimes|array|max:20', 'function_keys.*' => 'string|max:80|regex:/^[a-z0-9_]+$/',
            'contract_types' => 'sometimes|array', 'contract_types.*' => 'in:cdi,cdd,stage,alternance',
            'requires' => 'sometimes|array', 'requires.*' => 'array', 'requires.*.*' => 'string|max:80|regex:/^[a-z_]+\\.[a-z_]+$/',
        ]);

        return response()->json(ContractTemplateService::present(
            ContractTemplateService::platformCreate($validated, $this->actorId($request))
        ), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'sometimes|nullable|string',
            'body_html' => 'sometimes|string',
            'header_html' => 'sometimes|nullable|string',
            'footer_html' => 'sometimes|nullable|string',
            'contract_type' => 'sometimes|nullable|string|max:50',
            'market_key' => 'sometimes|nullable|string|max:10',
            'jobdomain_key' => 'sometimes|nullable|string|max:50',
            'effective_date' => 'sometimes|nullable|date',
            'jurisdiction' => 'sometimes|nullable|string|max:100',
            // ADR-934 — the smart contract of a job function : functions served, contract types covered, requirements per type
            'function_keys' => 'sometimes|array|max:20', 'function_keys.*' => 'string|max:80|regex:/^[a-z0-9_]+$/',
            'contract_types' => 'sometimes|array', 'contract_types.*' => 'in:cdi,cdd,stage,alternance',
            'requires' => 'sometimes|array', 'requires.*' => 'array', 'requires.*.*' => 'string|max:80|regex:/^[a-z_]+\\.[a-z_]+$/',
        ]);

        try {
            $t = ContractTemplateService::platformUpdate($id, $validated, $this->actorId($request));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(ContractTemplateService::present($t));
    }

    public function version(Request $request, int $id): JsonResponse
    {
        return response()->json(ContractTemplateService::present(
            ContractTemplateService::platformVersion($id, $this->actorId($request))
        ), 201);
    }

    /** MF-5 — duplicate into a new model (same scope), draft, associations not copied. */
    public function duplicate(Request $request, int $id): JsonResponse
    {
        return response()->json(ContractTemplateService::present(
            ContractTemplateService::platformDuplicate($id, null, $this->actorId($request))
        ), 201);
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(ContractTemplateService::present(ContractTemplateService::platformPublish($id, $this->actorId($request))));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422); // ADR-934.2 : legal validation required
        }
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        return response()->json(ContractTemplateService::present(
            ContractTemplateService::platformArchive($id, $this->actorId($request))
        ));
    }

    /** Validation JURIDIQUE — décision distincte de la publication technique. */
    public function legalStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['legal_status' => 'required|string']);

        try {
            $t = ContractTemplateService::platformSetLegalStatus($id, $validated['legal_status'], $this->actorId($request));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(ContractTemplateService::present($t));
    }

    /** Aperçu PDF FIDÈLE (même pipeline), échantillon ou contenu non enregistré. Sans émission. */
    public function previewPdf(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $validated = $request->validate([
            'template_id' => 'required|integer',
            'body_html' => 'sometimes|string',
            'header_html' => 'sometimes|nullable|string', 'footer_html' => 'sometimes|nullable|string', // MF-5 : the whole page
            // ADR-934 — preview the smart contract for a situation (contract type, part time, fixed-term reason…)
            'situation' => 'sometimes|array', 'situation.*' => 'nullable|string|max:300',
            'format' => 'sometimes|in:pdf,html',
        ]);
        $template = DocumentTemplate::whereNull('company_id')->where('subject_type', 'contract')->findOrFail($validated['template_id']);

        if ($request->hasAny(['body_html', 'header_html', 'footer_html'])) {
            $template = $template->replicate();
            foreach (['body_html', 'header_html', 'footer_html'] as $part) {
                if ($request->has($part)) {
                    $template->{$part} = \App\Core\Documents\Services\HtmlSanitizer::sanitize($validated[$part] ?? '');
                }
            }
        }

        $variables = collect(DocumentVariableResolver::availableVariables('contract'))
            ->mapWithKeys(fn ($v) => [$v['key'] => '['.($v['label'] ?? $v['key']).']'])->all();
        $variables = array_merge($variables, array_intersect_key((array) ($validated['situation'] ?? []), $variables));
        if (($validated['format'] ?? 'pdf') === 'html') {
            return response()->json(['html' => app(DocumentPdfGenerator::class)->renderHtml($template, $variables), 'preview' => true]);
        }
        $pdf = app(DocumentPdfGenerator::class)->renderPdf($template, $variables);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="apercu-modele.pdf"', 'X-Preview' => 'true']);
    }

    /** ADR-934.2 — legal review of a submitted template (designated reviewer : note + attestation) */
    public function legalReview(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['decision' => 'required|in:validated,changes_requested', 'note' => 'required|string|min:10|max:500',
            'source_checked' => 'exclude_unless:decision,validated|accepted']);
        try {
            $t = ContractTemplateService::platformLegalReview($id, $request->user('platform'), $d);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(ContractTemplateService::present($t));
    }
}
