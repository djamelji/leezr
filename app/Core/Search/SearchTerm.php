<?php

namespace App\Core\Search;

use Illuminate\Support\Str;

/** ADR-935 — the typed term : trimmed, bounded, with a LIKE pattern safe for user input. */
final class SearchTerm
{
    public const MIN = 2;

    public const MAX = 80;

    public function __construct(public readonly string $raw) {}

    public static function from(string $q): self
    {
        return new self(mb_substr(trim(preg_replace('/\s+/u', ' ', $q)), 0, self::MAX));
    }

    public function usable(): bool
    {
        return mb_strlen($this->raw) >= self::MIN;
    }

    /** `%term%`, LIKE wildcards escaped. MySQL's *_ci collations already ignore case and accents. */
    public function like(): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $this->raw).'%';
    }

    /** Accent / case folded form for in-memory matching. */
    public function folded(): string
    {
        return self::fold($this->raw);
    }

    public static function fold(?string $s): string
    {
        return mb_strtolower(Str::ascii((string) $s));
    }
}
