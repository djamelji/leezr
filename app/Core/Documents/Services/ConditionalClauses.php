<?php

namespace App\Core\Documents\Services;

/**
 * ADR-934 — conditional clauses of a document template (ONE template per job function, composed per situation) :
 *
 *   {{#if contract.contract_type == cdd}} … {{else}} … {{/if}}
 *   {{#if contract.contract_type in cdd,stage}} … {{/if}}      {{#if contract.part_time}} … {{/if}}      {{#if !contract.cdd_reason}} …
 *
 * Evaluated BEFORE the strict {{ var }} substitution, on the same variables : no code execution, only comparisons of
 * resolved values (== != in, truthiness). Blocks may be nested. An unknown variable is empty (false).
 */
final class ConditionalClauses
{
    private const BLOCK = '/\{\{#if\s+([^}]+?)\s*\}\}((?:(?!\{\{#if\s).)*?)\{\{\/if\}\}/s';

    public static function compose(string $html, array $variables): string
    {
        $html = self::unwrapEditorMarkers($html);

        // innermost blocks first, until none remains (bounded : a malformed template never loops)
        for ($i = 0; $i < 50 && preg_match(self::BLOCK, $html); $i++) {
            $html = preg_replace_callback(self::BLOCK, function ($m) use ($variables) {
                [$then, $else] = array_pad(preg_split('/\{\{else\}\}/', $m[2], 2), 2, '');

                return self::holds(trim($m[1]), $variables) ? $then : $else;
            }, $html) ?? $html;
        }

        return $html;
    }

    /**
     * MF-5 — the Core editor saves a clause marker as a chip (`<span data-clause="…">{{#if …}}</span>`) and, when it
     * stands between two blocks, inside its own paragraph. Both wrappers are removed before composing, so a template
     * edited in the editor renders exactly like the same template written by hand (no empty paragraph, no stray tag).
     */
    public static function unwrapEditorMarkers(string $html): string
    {
        $html = preg_replace('#<span\b[^>]*\bdata-clause="[^"]*"[^>]*>\s*(\{\{(?:\#if\s[^}]*|else|/if)\}\})\s*</span>#i', '$1', $html) ?? $html;

        return preg_replace('#<p\b[^>]*>\s*((?:\{\{(?:\#if\s[^}]*|else|/if)\}\}\s*)+)</p>#i', '$1', $html) ?? $html;
    }

    public static function holds(string $expr, array $variables): bool
    {
        $value = fn (string $k) => trim(mb_strtolower((string) ($variables[trim($k)] ?? '')));
        if (preg_match('/^([\w.]+)\s*(==|!=)\s*(.+)$/u', $expr, $m)) {
            $equal = $value($m[1]) === mb_strtolower(trim($m[3], " \"'"));

            return $m[2] === '==' ? $equal : ! $equal;
        }
        if (preg_match('/^([\w.]+)\s+in\s+(.+)$/u', $expr, $m)) {
            return in_array($value($m[1]), array_map(fn ($v) => mb_strtolower(trim($v, " \"'")), explode(',', $m[2])), true);
        }
        if (preg_match('/^!\s*([\w.]+)$/', $expr, $m)) {
            return in_array($value($m[1]), ['', '0', 'false', 'non', 'no'], true);
        }

        return ! in_array($value($expr), ['', '0', 'false', 'non', 'no'], true);
    }

    /** @return list<string> variables read by the conditions (the template « uses » them) */
    public static function variables(string $html): array
    {
        preg_match_all('/\{\{#if\s+!?\s*([\w.]+)/', $html, $m);

        return array_values(array_unique($m[1]));
    }
}
