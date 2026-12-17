<?php

namespace App\Core\Home;

use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleManifest;
use App\Core\Modules\ModuleRegistry;
use Illuminate\Support\Str;

/** R2.3 Q1 — the priority / decision sources open to the viewer (active module + the provider's OWN gate). */
final class HomeSources
{
    /** @return array<int, string> the snake_case basenames of the providers open to the viewer */
    public static function for(HomeContext $ctx): array
    {
        $keys = [];
        foreach (ModuleRegistry::forScope('company') as $manifest) {
            /** @var ModuleManifest $manifest */
            $providers = [...$manifest->capabilities->priorityProviders, ...$manifest->capabilities->decisionProviders];
            if ($providers === [] || ! ModuleGate::isActive($ctx->company, $manifest->key)) {
                continue;
            }
            foreach ($providers as $class) {
                try {
                    $provider = app($class);
                    if ($provider instanceof HomeSource && $provider->appliesTo($ctx)) {
                        $keys[] = Str::snake(class_basename($class));
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return array_values(array_unique($keys));
    }
}
