<?php

namespace App\Core\Home;

/** ADR-776 — one « À traiter » item. Label = i18n key `home.priorities.<key>` on the frontend. */
final class HomePriority
{
    public const SEVERITIES = ['error', 'warning', 'info'];

    /**
     * @param  string  $key       unique across modules
     * @param  string  $space     intent space the item belongs to (NavGroupRegistry)
     * @param  array   $to        route location opening the treatment ({name, params?, query?})
     */
    public static function make(string $key, int $count, string $severity, string $icon, array $to, string $space, array $extra = []): array
    {
        return ['key' => $key, 'count' => $count, 'severity' => $severity, 'icon' => $icon, 'to' => $to, 'space' => $space] + self::enrich($extra);
    }

    /**
     * R2.3 (G5) — OPTIONAL detail of the FIRST item of a priority, read by the provider from its own source (never
     * invented) : `subject` (a person or a need, e.g. « Lucas Bernard »), `detail` (a short machine key or text the
     * client translates, e.g. « contract_end »), `due_at` (Y-m-d or ISO date-time). Absent keys stay absent : the
     * menu badge and the older readers keep the original six fields.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, string>
     */
    public static function enrich(array $extra): array
    {
        return array_filter(array_intersect_key($extra, array_flip(self::DETAIL)), fn ($v) => is_string($v) && $v !== '');
    }

    public const DETAIL = ['subject', 'detail', 'due_at'];
}
