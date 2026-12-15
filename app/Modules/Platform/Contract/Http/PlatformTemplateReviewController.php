<?php

namespace App\Modules\Platform\Contract\Http;

use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\Services\HtmlSanitizer;
use App\Core\Documents\Services\TemplateReviewAssistant;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * MF-5 (plan §7) — the review assistant of the Platform contract template editor (JobDomain libraries). Reviews the
 * draft on screen (sanitised, never saved here), returns suggestions the person inserts or ignores. Read-only for
 * the template ; audited through the AI request log.
 */
class PlatformTemplateReviewController extends Controller
{
    public function status(TemplateReviewAssistant $assistant): JsonResponse
    {
        return response()->json(['available' => $assistant->available()]);
    }

    public function review(Request $request, int $id, TemplateReviewAssistant $assistant): JsonResponse
    {
        $v = $request->validate([
            'header_html' => 'sometimes|nullable|string|max:200000',
            'body_html' => 'sometimes|nullable|string|max:400000',
            'footer_html' => 'sometimes|nullable|string|max:200000',
            'field_labels' => 'sometimes|array|max:400',
            'field_labels.*' => 'nullable|string|max:120',
        ]);
        $template = DocumentTemplate::whereNull('company_id')->where('subject_type', 'contract')->findOrFail($id)->replicate();
        foreach (['header_html', 'body_html', 'footer_html'] as $part) {
            if ($request->has($part)) {
                $template->{$part} = HtmlSanitizer::sanitize($v[$part] ?? '');
            }
        }
        $template->id = $id;

        try {
            $suggestions = $assistant->review($template, $v['field_labels'] ?? [], [
                'name' => $template->name,
                'kind' => __('employment contract'),
                'audience' => ($trade = data_get($template->metadata, 'jobdomain_key')) ? __('trade: :key', ['key' => $trade]) : null,
            ], null, (int) $request->user()->id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json(['data' => $suggestions]);
    }
}
