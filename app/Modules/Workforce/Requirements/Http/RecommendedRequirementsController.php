<?php

namespace App\Modules\Workforce\Requirements\Http;

use App\Core\Documents\DocumentType;
use App\Core\Models\Company;
use App\Core\Presets\PresetService;
use App\Core\Requirements\Requirement;
use App\Core\Requirements\RequirementAuthority;
use App\Core\Workforce\JobRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * ADR-955 (lot C) — the documents the company's JobDomain RECOMMENDS per position (its linked, published requirements
 * preset), offered to an EXISTING company : preview per item (new / already required / customised / position missing)
 * and explicit adoption of the chosen items through the existing preset engine (PresetService::apply : registry copies,
 * application record, audit). ADR-820 kept : nothing is required until the company adopts it ; the platform preset is
 * never modified. Person-level documents only (fields and company documents stay in the editor).
 */
class RecommendedRequirementsController
{
    public function index(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $preset = self::preset($company);
        if (! $preset) {
            return response()->json(['available' => false, 'items' => []]);
        }
        $content = PresetService::content($preset);
        $adapter = PresetService::adapter('requirements');
        $raw = $adapter->items($content);
        $positions = JobRole::withoutGlobalScopes()->where('company_id', $company->id)->whereNotNull('preset_item_key')->pluck('title', 'preset_item_key');
        $types = DocumentType::where('is_system', true)->where('scope', DocumentType::SCOPE_COMPANY_USER)->get(['id', 'code', 'label'])->keyBy('code');

        $items = collect($adapter->preview($company, $preset))
            ->filter(fn ($p) => ($raw[$p['key']]['kind'] ?? null) === 'document' && ($raw[$p['key']]['subject'] ?? Requirement::SUBJECT_PERSON) === Requirement::SUBJECT_PERSON)
            ->map(function ($p) use ($raw, $positions, $types) {
                $item = $raw[$p['key']];
                $keys = $item['job_role_keys'] ?? [];

                return ['key' => $p['key'], 'code' => $item['code'], 'label' => $types->get($item['code'])?->label ?? $item['code'],
                    'positions' => array_values(array_filter(array_map(fn ($k) => $positions[$k] ?? null, $keys))), 'all_positions' => $keys === [],
                    'status' => $p['status'], 'detail' => $p['detail'],
                    // proposed by default : a document the JobDomain targets at positions the company HAS (e.g. the driving
                    // licence for driving positions) ; a document asked from everyone stays an explicit choice
                    'suggested' => $p['status'] === 'new' && $keys !== []];
            })->values();

        return response()->json(['available' => true, 'preset' => ['family_key' => $preset->family_key, 'version' => $preset->version, 'label' => $preset->label],
            'authority' => RequirementAuthority::of($company->id), 'items' => $items]);
    }

    public function adopt(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $data = $request->validate(['keys' => 'required|array|min:1', 'keys.*' => 'string|max:200']);
        $preset = self::preset($company) ?? throw ValidationException::withMessages(['keys' => __('requirements.no_recommendation')]);
        // under the role authority a position requirement reaches nobody without an account : adopting would change nothing
        if (! RequirementAuthority::isPosition($company->id)) {
            throw ValidationException::withMessages(['keys' => __('requirements.recommended_needs_position_authority')]);
        }
        $raw = PresetService::adapter('requirements')->items(PresetService::content($preset));
        $keys = array_values(array_filter($data['keys'], fn ($k) => ($raw[$k]['kind'] ?? null) === 'document' && ($raw[$k]['subject'] ?? Requirement::SUBJECT_PERSON) === Requirement::SUBJECT_PERSON));
        if ($keys === []) {
            throw ValidationException::withMessages(['keys' => __('requirements.no_recommendation')]);
        }

        return response()->json(PresetService::apply($company, $preset, $keys, 'user', $request->user()?->id));
    }

    /** The published (or pinned) requirements preset the company's JobDomain recommends, if any. */
    private static function preset(Company $company): ?object
    {
        if (! $company->jobdomain_key) {
            return null;
        }
        $rec = collect(PresetService::recommendationsFor($company->jobdomain_key, $company->market_key))
            ->first(fn ($r) => $r['kind'] === 'requirements' && $r['usable']);

        return $rec ? PresetService::find('requirements', (int) $rec['effective_id']) : null;
    }
}
