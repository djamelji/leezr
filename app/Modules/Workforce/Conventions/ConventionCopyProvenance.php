<?php

namespace App\Modules\Workforce\Conventions;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-921 — a copy received from the convention (a function of its classification, a conventional absence type) is
 * `inherited` and follows the validated changes. As soon as the COMPANY edits it (outside the propagation itself), it
 * becomes `overridden` and is kept as the company set it. Explicit provenance : never deduced from values.
 */
final class ConventionCopyProvenance
{
    private const ORIGINS = ['convention_classification', 'convention'];

    public function updating(Model $model): void
    {
        if (ConventionPropagation::$applying) {
            return;
        }
        $meta = (array) $model->getOriginal('metadata');
        if (! in_array($meta['origin'] ?? null, self::ORIGINS, true) || ($meta['provenance'] ?? null) === 'overridden') {
            return;
        }
        $edited = array_diff(array_keys($model->getDirty()), ['metadata', 'updated_at']) !== []
            || (($model->metadata['coefficient'] ?? null) !== ($meta['coefficient'] ?? null))
            || (($model->metadata['conventional_days'] ?? null) != ($meta['conventional_days'] ?? null));
        if ($edited) {
            $model->metadata = array_merge((array) $model->metadata, ['provenance' => 'overridden', 'overridden_at' => now()->toIso8601String()]);
        }
    }
}
