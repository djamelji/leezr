<?php

namespace App\Modules\Platform\Jobdomains\Http;

use App\Core\Jobdomains\Jobdomain;
use App\Modules\Platform\Jobdomains\JobdomainCapabilitiesEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** MF-4 — a trade's declared capabilities (population dimensions and values, act presets, activities) */
class JobdomainCapabilitiesController
{
    public function __construct(private readonly JobdomainCapabilitiesEditor $editor) {}

    public function show(int $id): JsonResponse
    {
        return response()->json($this->editor->payload(Jobdomain::findOrFail($id)));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        if ($request->boolean('reset')) { // back to the trade's code defaults
            return response()->json($this->editor->reset($jd, $request->user('platform')?->id));
        }
        $data = $request->validate(JobdomainCapabilitiesEditor::rules());

        return response()->json($this->editor->apply($jd, array_intersect_key($data, array_flip(\App\Core\Jobdomains\JobdomainCapabilities::BLOCKS)), $request->user('platform')?->id));
    }
}
