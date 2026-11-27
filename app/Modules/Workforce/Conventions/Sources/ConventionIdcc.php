<?php

namespace App\Modules\Workforce\Conventions\Sources;

/** ADR-916 — IDCC as one canonical string (« 0016 » = « 16 ») ; DSN markers that mean « no convention » are not conventions. */
final class ConventionIdcc
{
    /** DSN codes that declare the ABSENCE of a convention (or a status outside conventions) — never offered as one */
    public const NOT_A_CONVENTION = ['9999', '9998'];

    public static function normalize(?string $idcc): ?string
    {
        $v = trim((string) $idcc);
        if ($v === '') {
            return null;
        }

        return ctype_digit($v) ? (string) (int) $v : $v;
    }

    public static function isConvention(?string $idcc): bool
    {
        $v = trim((string) $idcc);

        return $v !== '' && ! in_array(str_pad(ltrim($v, '0'), 4, '0', STR_PAD_LEFT), self::NOT_A_CONVENTION, true);
    }
}
