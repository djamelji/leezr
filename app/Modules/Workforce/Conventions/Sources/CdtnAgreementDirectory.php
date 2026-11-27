<?php

namespace App\Modules\Workforce\Conventions\Sources;

use Illuminate\Support\Facades\Http;

/**
 * ADR-916 — identity of a convention from the Code du travail numérique (Ministère du Travail) : official title, short
 * title, Légifrance container (KALICONT) and covered headcount, by IDCC. Read-only public API ; an IDCC it does not know
 * returns null (never a guessed title).
 */
final class CdtnAgreementDirectory
{
    public function __construct(private readonly string $baseUrl = 'https://code.travail.gouv.fr') {}

    /** @return array{idcc: string, title: string, short_title: ?string, kali_ref: ?string, url: ?string, headcount: ?int}|null */
    public function find(string $idcc): ?array
    {
        $num = ConventionIdcc::normalize($idcc);
        if ($num === null) {
            return null;
        }
        $res = Http::acceptJson()->timeout(15)->get(rtrim($this->baseUrl, '/').'/api/idcc', ['q' => $num]);
        if (! $res->successful()) {
            return null;
        }
        foreach ((array) $res->json('hits.hits', []) as $hit) {
            $s = $hit['_source'] ?? [];
            if (ConventionIdcc::normalize((string) ($s['num'] ?? '')) !== $num || empty($s['title'])) {
                continue;
            }
            preg_match('/(KALICONT\d+)/', (string) ($s['url'] ?? ''), $m);

            return ['idcc' => $num, 'title' => (string) $s['title'], 'short_title' => $s['shortTitle'] ?? null, 'kali_ref' => $m[1] ?? null,
                'url' => isset($m[1]) ? 'https://www.legifrance.gouv.fr/conv_coll/id/'.$m[1] : ($s['url'] ?? null), 'headcount' => isset($s['effectif']) ? (int) $s['effectif'] : null];
        }

        return null;
    }
}
