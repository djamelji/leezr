<?php

namespace App\Modules\Platform\Jobdomains\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Jobdomains\Jobdomain;
use App\Modules\Platform\Jobdomains\JobdomainFunctions;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-934 — JobDomain › Fonctions métier : the trade's job functions, their requirements and their smart contract */
class JobdomainFunctionsController
{
    public function __construct(private readonly JobdomainFunctions $functions) {}

    public function show(int $id): JsonResponse
    {
        return response()->json($this->functions->show(Jobdomain::findOrFail($id)));
    }

    public function save(Request $request, int $id): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $d = $request->validate([
            'functions' => 'present|array|max:60',
            'functions.*.key' => 'required|string|max:60|regex:/^[a-z0-9_]+$/|distinct',
            'functions.*.title' => 'required|string|min:2|max:120',
            'functions.*.department_key' => 'nullable|string|max:60',
            'functions.*.level' => 'nullable|string|max:40',
            'functions.*.activities' => 'nullable|array', 'functions.*.activities.*' => 'string|max:40',
            'functions.*.category' => 'nullable|string|max:60',
            'functions.*.coefficient' => 'nullable|string|max:32',
            'functions.*.sub_sector' => 'nullable|string|max:60',
            'functions.*.staff_group' => JobdomainAutomationController::dimensionRule($jd, 'staff_group'), // MF-4 (C6) : the trade's declared values
            'functions.*.access_role' => 'nullable|string|max:60',
            'functions.*.requirements' => 'nullable|array|max:40',
            'functions.*.requirements.*.kind' => 'required|in:field,document',
            'functions.*.requirements.*.code' => 'required|string|max:80',
            'functions.*.requirements.*.level' => 'nullable|in:recommended,default,configurable_required',
            'departments' => 'present|array|max:40',
            'departments.*.key' => 'required|string|max:60|regex:/^[a-z0-9_]+$/',
            'departments.*.name' => 'required|string|max:120',
            'departments.*.parent_key' => 'nullable|string|max:60',
        ]);
        $out = $this->functions->store($jd, $d['functions'], $d['departments'], $request->user('platform')?->id);
        app(AuditLogger::class)->logPlatform('jobdomain.functions_saved', 'jobdomain', $jd->key, ['metadata' => ['functions' => count($d['functions'])]]);

        return response()->json($out);
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $out = $this->functions->publish($jd, $request->user('platform')?->id);
        app(AuditLogger::class)->logPlatform('jobdomain.functions_published', 'jobdomain', $jd->key, ['metadata' => ['version' => $out['published_version']]]);

        return response()->json($out);
    }

    /** « Contrat type » : the smart contract of the function, created with a common base and conditional clauses when missing */
    public function contract(Request $request, int $id, string $key): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $role = collect($this->functions->show($jd)['functions'])->firstWhere('key', $key);
        abort_unless($role !== null, 404, 'Unknown job function.');
        $t = $this->functions->contractTemplate($jd, $key, (string) $role['title'], $request->user('platform')?->id);

        return response()->json(ContractTemplateService::present($t) + ['body_html' => $t->body_html, 'header_html' => $t->header_html, 'footer_html' => $t->footer_html]);
    }

    /** ADR-934.2 — read the smart contract of a function (trade readers and the legal reviewer) — never creates it */
    public function readContract(int $id, string $key): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $t = \App\Core\Documents\DocumentTemplate::whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)->orderByDesc('version')->get()
            ->first(fn ($x) => ContractTemplateService::attrs($x)['jobdomain_key'] === $jd->key && in_array($key, ContractTemplateService::attrs($x)['function_keys'], true));
        abort_unless($t !== null, 404, 'No smart contract for this function.');

        return response()->json(ContractTemplateService::present($t) + ['body_html' => $t->body_html, 'header_html' => $t->header_html, 'footer_html' => $t->footer_html]);
    }
}
