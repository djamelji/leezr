<?php

namespace App\Modules\Platform\Markets\Law;

use Illuminate\Support\Facades\Http;

/**
 * ADR-925 — the labour code as published by the Ministry of Labour (code.travail.gouv.fr, LEGI text with its Légifrance
 * identifier and version date). Outbound calls only where `conventions.law.enabled` (OFF by default, GO per environment).
 */
final class CdtnLabourCodeSource implements LabourCodeSource
{
    public function __construct(private readonly string $baseUrl = 'https://code.travail.gouv.fr') {}

    public function article(string $num): ?array
    {
        abort_unless((bool) config('conventions.law.enabled'), 503, 'Official labour code source disabled here');
        $slug = strtolower($num);
        $res = Http::timeout(20)->retry(2, 500, throw: false)->get(rtrim($this->baseUrl, '/').'/code-du-travail/'.$slug);
        if (! $res->successful()) {
            return null;
        }

        return self::parse((string) $res->body(), $num, rtrim($this->baseUrl, '/').'/code-du-travail/'.$slug);
    }

    /** the page → {legiarti, version_date, text} ; null when the page does not carry an article */
    public static function parse(string $html, string $num, ?string $url = null): ?array
    {
        preg_match('/idArticle=(LEGIARTI\d+)/', $html, $id);
        // tags become spaces (blocks are adjacent), entities decoded, every space (incl. non-breaking) collapsed
        $text = trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', html_entity_decode(preg_replace('/<[^>]+>/', ' ', preg_replace('#<script.*?</script>#s', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (! preg_match('#Mis à jour le : (\d\d)/(\d\d)/(\d{4}) #u', $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = $m[0][1] + strlen($m[0][0]);
        $end = strpos($text, 'Avez-vous trouvé') !== false ? strpos($text, 'Avez-vous trouvé') : strlen($text);
        $body = trim(substr($text, $start, $end - $start));

        return $body === '' ? null : ['num' => strtoupper($num), 'legiarti' => $id[1] ?? null, 'version_date' => "{$m[3][0]}-{$m[2][0]}-{$m[1][0]}",
            'text' => $body, 'url' => $url, 'legifrance_url' => isset($id[1]) ? 'https://www.legifrance.gouv.fr/codes/article_lc/'.$id[1] : null];
    }

    public function name(): string
    {
        return 'official:code.travail.gouv.fr';
    }
}
