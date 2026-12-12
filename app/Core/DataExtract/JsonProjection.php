<?php

namespace App\Core\DataExtract;

/**
 * P1b (ADR-966) — a JSON column is never exported raw : only its CLASSIFIED top-level keys are kept ; an unknown key (written
 * by a future code path) is dropped and remembered, so the provider declares it in the manifest until it is classified.
 */
final class JsonProjection
{
    /** @var array<string, array<string, true>> label → unknown keys met */
    private array $dropped = [];

    /**
     * @param  list<string>  $keys  classified keys, exported
     * @param  list<string>  $excluded  classified keys deliberately NOT exported (technical, internal ids…) : dropped silently
     */
    public function keep(?string $json, array $keys, string $label, array $excluded = []): string
    {
        $data = $json === null ? null : json_decode($json, true);
        if (! is_array($data) || $data === []) {
            return '';
        }
        foreach (array_diff(array_keys($data), $keys, $excluded) as $unknown) {
            $this->dropped[$label][(string) $unknown] = true;
        }
        $kept = array_intersect_key($data, array_flip($keys));

        return $kept === [] ? '' : json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Declares every unknown key met, once per JSON column. */
    public function declareDropped(ExtractSink $sink): void
    {
        foreach ($this->dropped as $label => $keys) {
            ksort($keys);
            $sink->exclude("$label : keys not yet classified : ".implode(', ', array_keys($keys)), 'unclassified — never exported until classified');
        }
    }
}
