<?php

namespace App\Core\DataExtract;

/**
 * P1b (ADR-966) — a JSON column is never exported raw : only its CLASSIFIED keys are kept ; an unknown key (written by a
 * future code path) is dropped and remembered — its name only, never its value — so the provider declares it in the
 * manifest until it is classified. The classification is declarative and belongs to the provider ; Core knows no key.
 *
 * Keys are paths (P1b-4 bis) : « a » keeps the whole value of a (a classified business map), « a.b » keeps only b inside a
 * (every other key of a is unknown), « a.*.b » keeps b in every item of the list a.
 *
 * P1c-6 (ADR-980) — a kept value may be MAPPED (same path syntax) : an internal id becomes its archive reference (employee
 * number, member name…), optionally under another key. The reference is the CURRENT archive key of what the id designated
 * — a resolution aid, not a value the snapshot recorded. Four states stay distinct : key absent (never written), value null
 * (written null), resolved (the reference), unresolved (null AND « <key>_unresolved »: true — never the raw id, never a
 * silent '' ; counted in the manifest).
 */
final class JsonProjection
{
    /** @var array<string, array<string, true>> label → unknown key paths met */
    private array $dropped = [];

    /** @var array<string, \Closure|array{0: string, 1: \Closure}> the resolvers of the current keep() */
    private array $map = [];

    /** @var array<string, int> label → references met that did not resolve */
    private array $unresolved = [];

    /**
     * @param  list<string>  $keys  classified key paths, exported
     * @param  list<string>  $excluded  classified key paths deliberately NOT exported (technical, internal ids, storage paths…) : dropped silently
     * @param  array<string, \Closure|array{0: string, 1: \Closure}>  $map  kept path → resolver, or [new key, resolver]
     */
    public function keep(?string $json, array $keys, string $label, array $excluded = [], array $map = []): string
    {
        $data = $json === null ? null : json_decode($json, true);
        if (! is_array($data) || $data === []) {
            return '';
        }
        $this->map = $map;
        $kept = $this->project($data, self::tree($keys), self::tree($excluded), '', $label);
        $this->map = [];

        return $kept === [] ? '' : json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Declares the unknown keys met, once per JSON column : their COUNT in the archive — never their names (P1c-6, ADR-980 : a
     * key nobody classified may itself be personal, a name, an identifier) ; the names go to the platform's technical log
     * only, where they are needed to classify them.
     */
    public function declareDropped(ExtractSink $sink): void
    {
        foreach ($this->dropped as $label => $keys) {
            ksort($keys);
            $sink->exclude(':label : :count key(s) not yet classified', 'unclassified — never exported until classified', 'unclassified_keys', ['label' => $label, 'count' => count($keys)]);
            \Illuminate\Support\Facades\Log::notice('data_extract.unclassified_keys', ['label' => $label, 'keys' => array_keys($keys)]);
        }
        foreach ($this->unresolved as $label => $count) {
            $sink->exclude(':label : :count reference(s) that no longer resolve', 'kept as null, marked « _unresolved » — never the internal id', 'unresolved_references', ['label' => $label, 'count' => $count]);
        }
    }

    private function project(array $data, array $keep, array $excluded, string $prefix, string $label): array
    {
        if (array_is_list($data) && isset($keep['*'])) {
            return array_map(fn ($item) => is_array($item) && $keep['*'] !== true
                ? $this->project($item, $keep['*'], is_array($excluded['*'] ?? null) ? $excluded['*'] : [], $prefix.'*.', $label)
                : $item, $data);
        }
        $out = [];
        foreach ($data as $key => $value) {
            $rule = $keep[$key] ?? null;
            if ($rule === true && isset($this->map[$prefix.$key])) {
                [$as, $resolve] = is_array($this->map[$prefix.$key]) ? $this->map[$prefix.$key] : [$key, $this->map[$prefix.$key]];
                $missed = 0;
                $one = function ($v) use ($resolve, &$missed) {
                    $ref = $v === null ? null : $resolve($v);
                    if ($v !== null && ($ref === null || $ref === '')) {
                        $missed++;

                        return null;
                    }

                    return $ref === null ? null : (string) $ref;
                };
                $out[$as] = is_array($value) ? array_map($one, $value) : $one($value);
                if ($missed > 0) {
                    $out[$as.'_unresolved'] = true;
                    $this->unresolved[$label] = ($this->unresolved[$label] ?? 0) + $missed;
                }
            } elseif ($rule === true) {
                $out[$key] = $value;
            } elseif (is_array($rule) && is_array($value)) {
                $out[$key] = $this->project($value, $rule, is_array($excluded[$key] ?? null) ? $excluded[$key] : [], $prefix.$key.'.', $label);
            } elseif (is_array($rule)) {
                $out[$key] = $value; // a scalar where a structure was classified : the value itself (null, flag) carries no sub-key
            } elseif (($excluded[$key] ?? null) !== true) {
                $this->dropped[$label][$prefix.$key] = true;
            }
        }

        return $out;
    }

    /** @param  list<string>  $paths  « a », « a.b », « a.*.b » → nested tree, true = whole value */
    private static function tree(array $paths): array
    {
        $tree = [];
        foreach ($paths as $path) {
            $node = &$tree;
            $parts = explode('.', $path);
            foreach ($parts as $i => $part) {
                if ($i === count($parts) - 1) {
                    $node[$part] = true;
                } else {
                    if (! isset($node[$part]) || $node[$part] === true) {
                        $node[$part] = isset($node[$part]) ? true : [];
                    }
                    if ($node[$part] === true) {
                        break; // a parent kept whole already covers its children
                    }
                    $node = &$node[$part];
                }
            }
            unset($node);
        }

        return $tree;
    }
}
