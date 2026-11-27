<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;

/**
 * ADR-916 — what happens, automatically, once the legal reviewer VALIDATES a provision : the change is recorded, its
 * consequences for every JobDomain and company concerned are prepared at its effective date, and the presets of the
 * convention are recompiled. Nothing is written into a company : what needs its agreement waits for its decision.
 */
final class ConventionValidationPipeline
{
    public function __construct(private readonly ConventionChangeAnalyzer $analyzer, private readonly ConventionPresetCompiler $compiler) {}

    public function onValidated(ConventionCollectiveRule $rule): array
    {
        $change = ConventionChange::create(['convention_collective_id' => $rule->convention_collective_id, 'convention_collective_rule_id' => $rule->id, 'kind' => 'rule_validated',
            'rule_key' => $rule->rule_key, 'population_key' => $rule->population_key, 'effective_from' => $rule->effective_from?->toDateString(),
            'after' => ['value' => $rule->value, 'reference' => $rule->reference], 'status' => 'open']);

        return ['change' => $change->id, 'impacts' => $this->analyzer->analyse($change), 'presets' => $this->compiler->compile(ConventionCollective::findOrFail($rule->convention_collective_id))];
    }
}
