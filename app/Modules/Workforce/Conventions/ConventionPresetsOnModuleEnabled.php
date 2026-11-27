<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Events\ModuleEnabled;

/**
 * ADR-918.1 — a module activated later (an option bought, a module switched on) may make convention presets usable :
 * they are PROPOSED to the company (never written, never twice). Only for a company with a confirmed convention.
 */
class ConventionPresetsOnModuleEnabled
{
    public function handle(ModuleEnabled $event): void
    {
        $company = $event->company->fresh();
        if (! $company?->default_convention_collective_id || $company->convention_confirmed_at === null) {
            return;
        }
        app(ConventionPresetApplier::class)->apply($company, 'suggest', null);
    }
}
