<?php

namespace App\Core\DataExtract;

use App\Core\Modules\ModuleRegistry;

/**
 * P1a — every dataset declared by the modules (manifest key `dataExtract`), in archive order. Discovery never depends on
 * a module being active today nor on its activation history : a company's data stays recoverable after deactivation.
 */
final class DataExtractRegistry
{
    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $all = [];
        foreach (ModuleRegistry::definitions() as $moduleKey => $manifest) {
            foreach ($manifest->dataExtract as $class) {
                $provider = app($class);
                if (! $provider instanceof DataExtractProvider) {
                    throw new \LogicException("$class (module $moduleKey) is not a DataExtractProvider");
                }
                foreach ($provider->datasets() as $dataset) {
                    if ($dataset->module() !== $moduleKey) {
                        throw new \LogicException("Dataset {$dataset->key} is declared by module $moduleKey : its key must start with « $moduleKey: »");
                    }
                    if (isset($all[$dataset->key])) {
                        throw new \LogicException("Dataset {$dataset->key} declared twice");
                    }
                    $all[$dataset->key] = $dataset;
                }
            }
        }
        uasort($all, fn (DatasetDefinition $a, DatasetDefinition $b) => [$a->order, $a->key] <=> [$b->order, $b->key]);

        return array_values($all);
    }
}
