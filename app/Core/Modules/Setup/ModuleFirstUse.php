<?php

namespace App\Core\Modules\Setup;

use App\Core\Models\Company;

/**
 * ADR-962.7 (H2) — the FIRST real use of a module, declared by the module itself (manifest `setup['first_use']`) :
 * the company's start-up list shows « add your first person », « create your first shipment »… instead of generic
 * chores. The Core never knows which trade the step belongs to (ADR-562) : it only lists what active modules declare.
 */
interface ModuleFirstUse
{
    /** Stable key of the step (i18n onboarding.steps.<camelKey>.label on the client). */
    public function key(): string;

    /** Has the company already done it once ? Cheap read only. */
    public function done(Company $company): bool;

    /** Where the step is done (a client route : name + query). */
    public function to(): array;

    /** Permission needed to do it ; the step is not proposed to someone who cannot. */
    public function permission(): string;
}
