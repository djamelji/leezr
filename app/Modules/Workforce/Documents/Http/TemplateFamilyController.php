<?php

namespace App\Modules\Workforce\Documents\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\Services\CompanyTemplateLifecycle;
use App\Core\Modules\ModuleGate;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Documents\TemplateFamilies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-962.85 (D7) — a family of document templates customised by the company from its module settings. */
class TemplateFamilyController extends Controller
{
    public function __construct(private readonly CompanyTemplateLifecycle $lifecycle) {}

    public function index(Request $request, string $family): JsonResponse
    {
        [$company, $f] = $this->family($request, $family);

        return response()->json(['templates' => $this->lifecycle->overview($company, $f['codes']),
            'variables' => collect(TemplateFamilies::labels($family))->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()]);
    }

    public function show(Request $request, string $family, int $id): JsonResponse
    {
        [$company, $f] = $this->family($request, $family);
        $t = $this->template($company->id, $f, $id);

        return response()->json(['template' => ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'version' => (int) $t->version,
            'source' => $t->company_id ? 'company' : 'reference', 'status' => CompanyTemplateLifecycle::status($t),
            'legal_status' => ($t->metadata ?? [])['legal_status'] ?? null,
            // what the editor will not keep, from the template this draft was copied from : said before editing
            'layout_warnings' => CompanyTemplateLifecycle::lossyFeatures(DocumentTemplate::query()->whereKey(($t->metadata ?? [])['from_template_id'] ?? $t->id)->value('body_html')),
            'body_html' => $t->body_html, 'header_html' => $t->header_html, 'footer_html' => $t->footer_html]]);
    }

    public function customize(Request $request, string $family): JsonResponse
    {
        [$company, $f] = $this->family($request, $family);
        $data = $request->validate(['code' => ['required', 'string', 'in:'.implode(',', $f['codes'])], 'from_id' => ['nullable', 'integer']]);
        $t = $this->lifecycle->customize($company, $data['code'], $data['from_id'] ?? null, $request->user()->id);
        $this->audit($company->id, 'document_template.customized', $t);

        return $this->show($request, $family, $t->id);
    }

    public function update(Request $request, string $family, int $id): JsonResponse
    {
        [$company, $f] = $this->family($request, $family);
        $this->template($company->id, $f, $id, ownOnly: true);
        $data = $request->validate(['name' => ['sometimes', 'string', 'max:150'], 'body_html' => ['sometimes', 'string', 'max:200000'],
            'header_html' => ['sometimes', 'nullable', 'string', 'max:50000'], 'footer_html' => ['sometimes', 'nullable', 'string', 'max:50000']]);
        try {
            $t = $this->lifecycle->update($company, $id, $data, TemplateFamilies::allowed($family));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
        $this->audit($company->id, 'document_template.updated', $t);

        return $this->show($request, $family, $t->id);
    }

    public function publish(Request $request, string $family, int $id): JsonResponse
    {
        [$company, $f] = $this->family($request, $family);
        $this->template($company->id, $f, $id, ownOnly: true);
        try {
            $t = $this->lifecycle->publish($company, $id, TemplateFamilies::allowed($family), $request->user()->id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
        $this->audit($company->id, 'document_template.published', $t);

        return $this->index($request, $family);
    }

    public function restore(Request $request, string $family): JsonResponse
    {
        [$company, $f] = $this->family($request, $family);
        $code = $request->validate(['code' => ['required', 'string', 'in:'.implode(',', $f['codes'])]])['code'];
        $this->lifecycle->restoreReference($company, $code);
        app(AuditLogger::class)->logCompany((int) $company->id, 'document_template.reference_restored', 'document_template', $code, ['metadata' => ['code' => $code]]);

        return $this->index($request, $family);
    }

    public function preview(Request $request, string $family, int $id): JsonResponse
    {
        [$company, $f] = $this->family($request, $family);

        return response()->json(['html' => $this->lifecycle->preview($this->template($company->id, $f, $id), TemplateFamilies::labels($family))]);
    }

    /** @return array{0: \App\Core\Models\Company, 1: array} */
    private function family(Request $request, string $family): array
    {
        $f = TemplateFamilies::get($family);
        abort_unless($f, 404);
        $company = $request->attributes->get('company');
        abort_unless(ModuleGate::isActive($company, $f['module']) && $request->user()->hasCompanyPermission($company, $f['permission']), 403);

        return [$company, $f];
    }

    private function template(int $companyId, array $f, int $id, bool $ownOnly = false): DocumentTemplate
    {
        return DocumentTemplate::query()->whereIn('code', $f['codes'])
            ->where(fn ($q) => $ownOnly ? $q->where('company_id', $companyId) : $q->whereNull('company_id')->orWhere('company_id', $companyId))
            ->findOrFail($id);
    }

    private function audit(int $companyId, string $action, DocumentTemplate $t): void
    {
        app(AuditLogger::class)->logCompany($companyId, $action, 'document_template', (string) $t->id, ['metadata' => ['code' => $t->code, 'version' => (int) $t->version]]);
    }
}
