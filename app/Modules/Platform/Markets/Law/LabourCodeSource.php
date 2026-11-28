<?php

namespace App\Modules\Platform\Markets\Law;

/**
 * ADR-925 — an official source of a Market's labour code : one article by its number, with its official identifier,
 * its version date and its exact text. Two implementations : the official publication read live (OFF unless enabled in
 * the environment) and a dated capture of it (replay, recipe). Nothing is ever invented here : absent = null.
 */
interface LabourCodeSource
{
    /** @return array{num: string, legiarti: ?string, version_date: ?string, text: string, url: ?string, legifrance_url: ?string}|null */
    public function article(string $num): ?array;

    public function name(): string;
}
