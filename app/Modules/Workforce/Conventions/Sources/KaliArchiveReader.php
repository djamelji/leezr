<?php

namespace App\Modules\Workforce\Conventions\Sources;

/**
 * ADR-916 — reads the official KALI open-data archive (DILA, licence ouverte), extracted on disk :
 *   conteneur (IDCC) → texts (base + attached : annexes, amendments, wage agreements) → sections → articles.
 * Yields the articles IN FORCE at a date or LATER (future amendments), with their official identifier, dates, state,
 * official topic tags (CALIPSO), section path and plain text. XML is parsed without network access nor entity expansion.
 */
final class KaliArchiveReader
{
    private const IN_FORCE = ['VIGUEUR', 'VIGUEUR_ETEN', 'VIGUEUR_NON_ETEN'];

    public function __construct(private readonly string $root) {}

    public function available(): bool
    {
        return is_dir($this->root.'/conteneur') && is_dir($this->root.'/article');
    }

    /** @return array{id: string, idcc: ?string, title: ?string, texts: list<array{id: string, title: string, group: string}>}|null */
    public function container(string $kaliCont): ?array
    {
        $x = $this->load('conteneur', $kaliCont);
        if (! $x) {
            return null;
        }
        $texts = [];
        foreach ($x->xpath('//STRUCTURE_TXT/TM') ?: [] as $tm) {
            foreach ($tm->LIEN_TXT as $l) {
                $texts[] = ['id' => (string) $l['idtxt'], 'title' => trim((string) $l['titretxt']), 'group' => trim((string) $tm->TITRE_TM)];
            }
        }

        return ['id' => $kaliCont, 'idcc' => trim((string) ($x->xpath('//META_CONTENEUR/NUM')[0] ?? '')) ?: null,
            'title' => trim((string) ($x->xpath('//META_CONTENEUR/TITRE')[0] ?? '')) ?: null, 'texts' => $texts];
    }

    /**
     * ADR-932 — every convention container (NATURE IDCC) of the archive with its state.
     *
     * @return \Generator<array{id: string, idcc: string, title: string, state: string}>
     */
    public function conventions(): \Generator
    {
        $dir = rtrim($this->root, '/').'/conteneur/KALI/CONT';
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'xml') {
                continue;
            }
            $x = $this->load('conteneur', $f->getBasename('.xml'));
            $num = trim((string) ($x?->xpath('//META_CONTENEUR/NUM')[0] ?? ''));
            if (! $x || trim((string) ($x->xpath('//META_COMMUN/NATURE')[0] ?? '')) !== 'IDCC' || ! ctype_digit($num)) {
                continue;
            }
            yield ['id' => $f->getBasename('.xml'), 'idcc' => ltrim($num, '0') ?: '0', 'title' => trim((string) ($x->xpath('//META_CONTENEUR/TITRE')[0] ?? '')),
                'state' => trim((string) ($x->xpath('//META_CONTENEUR/ETAT')[0] ?? ''))];
        }
    }

    /**
     * ADR-932 — the activity codes CITED by the official scope of a convention : the articles in force of its base text
     * under a « champ d'application » heading (or opening with it) and of the attached texts dedicated to its scope. A code
     * in a sentence that excludes is marked excluded. A citation is the text of the convention, not a ruling on a company.
     *
     * @return array<string, array{mention: string, article: ?string, article_ref: string, text: string}>
     */
    public function scopeCodes(string $kaliCont, string $date, string $pattern = '/\b(\d{2}\.\d{2}\s?[A-Z])\b/u'): array
    {
        $codes = [];
        foreach ($this->container($kaliCont)['texts'] ?? [] as $text) {
            $dedicated = (bool) preg_match('/champ d.application/iu', $text['title']);
            if (! $dedicated && ! in_array($text['group'], ['Texte de base', 'Textes Attachés'], true)) {
                continue; // wage and extension texts never define the scope
            }
            $struct = $this->load('texte/struct', $text['id']);
            if (! $struct) {
                continue;
            }
            $seen = [];
            $rank = 0;
            foreach ($this->articleIds($struct, [], $seen) as [$id, $path]) {
                $underScope = $dedicated || (bool) preg_match('/champ d.application|domaine d.application/iu', implode(' ', $path));
                // the scope opens a text : beyond its first articles only a « champ d'application » heading is read
                $a = ($underScope || $rank++ < 3) ? $this->article($id, $date) : null;
                // an opening article that states to whom the text applies (« s'applique », « concerne », « champ ») counts as scope
                if ($a === null || (! $underScope && ! preg_match('/champ d.application|domaine d.application|s.appliquent?\b|concerne\b|relevant\b/iu', $a['content']))) {
                    continue;
                }
                foreach (preg_split('/(?<=[.;:])\s+(?=[A-ZÉÈÀ«-])|\n+/u', $a['content']) as $sentence) {
                    $found = [];
                    if (preg_match_all($pattern, $sentence, $m)) {
                        foreach ($m[1] as $c) {
                            $found[] = [str_replace(' ', '', $c), null];
                        }
                    }
                    // ADR-933 : codes of the PREVIOUS nomenclatures (NAF 1993 / rév. 1 : « 63-1 E », « 60.2L ») kept as such,
                    // converted by the Market's official correspondence table by the caller
                    if (preg_match_all('/(?<![\d.])(\d{2})\s?[-.]\s?(\d)\s?([A-Z])\b(?!\.\d)/u', $sentence, $o, PREG_SET_ORDER)) {
                        foreach ($o as $x) {
                            $found[] = ["{$x[1]}.{$x[2]}{$x[3]}", 'previous'];
                        }
                    }
                    if (! $found) {
                        continue;
                    }
                    // ADR-933 : a citation that requires a main activity for third parties is conditional (said, never dropped)
                    $conditional = (bool) preg_match('/à titre principal|pour le compte (de tiers|d.autrui)/iu', $sentence);
                    $excluded = (bool) preg_match('/\bexclu|\bne (sont|relèvent) pas|\bà l.exception|\bsauf\b|\bhors\b/iu', $sentence);
                    foreach ($found as [$c, $nomenclature]) {
                        $c = $nomenclature ? "previous:$c" : $c;
                        // the most authoritative citation is kept : a text dedicated to the scope, then the base text, then an attached one
                        $rank = $dedicated ? 2 : ($text['group'] === 'Texte de base' ? 1 : 0);
                        $cited = ! $excluded;
                        $prev = $codes[$c] ?? null;
                        if ($prev === null || ($cited && $prev['mention'] === 'excluded') || ($cited === ($prev['mention'] === 'cited') && $rank > $prev['rank'])) {
                            $codes[$c] = ['mention' => $cited ? 'cited' : 'excluded', 'article' => $a['num'], 'article_ref' => $a['id'], 'text' => $text['title'], 'rank' => $rank,
                                'conditional' => $conditional, 'excerpt' => self::window($sentence, $c)];
                        }
                    }
                }
            }
        }
        ksort($codes);

        return $codes; // rank kept : the caller compares citations across nomenclatures
    }

    /** ADR-933 — the words around a cited code (what justifies it), not the beginning of a long sentence */
    private static function window(string $sentence, string $code): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $sentence));
        $raw = str_replace('previous:', '', $code);
        $needle = preg_match('/^(\d{2})\.(\d)([A-Z])$/', $raw, $m) ? "/{$m[1]}\s?[-.]\s?{$m[2]}\s?{$m[3]}/u" : '/'.preg_quote($raw, '/').'/u';
        $pos = preg_match($needle, $flat, $x, PREG_OFFSET_CAPTURE) ? mb_strlen(substr($flat, 0, $x[0][1])) : 0;
        $from = max(0, $pos - 120);

        return ($from > 0 ? '… ' : '').mb_substr($flat, $from, 600).(mb_strlen($flat) > $from + 600 ? ' …' : '');
    }

    /** @return \Generator<array<string, mixed>> articles in force on $date or later */
    public function articles(string $kaliCont, string $date): \Generator
    {
        $container = $this->container($kaliCont);
        $yielded = [];
        foreach ($container['texts'] ?? [] as $text) {
            $struct = $this->load('texte/struct', $text['id']);
            if (! $struct) {
                continue;
            }
            $seen = [];
            foreach ($this->articleIds($struct, [], $seen) as [$id, $path]) {
                if (isset($yielded[$id])) {
                    continue; // one article reachable from two sections is read once
                }
                $yielded[$id] = true;
                $a = $this->article($id, $date);
                if ($a !== null) {
                    yield $a + ['text_ref' => $text['id'], 'text_title' => $text['title'], 'text_group' => $text['group'], 'section_path' => $path];
                }
            }
        }
    }

    /** @return \Generator<array{0: string, 1: list<string>}> */
    private function articleIds(\SimpleXMLElement $node, array $path, array &$seen): \Generator
    {
        foreach ($node->xpath('.//LIEN_ART') ?: [] as $l) {
            yield [(string) $l['id'], $path];
        }
        foreach ($node->xpath('.//LIEN_SECTION_TA') ?: [] as $s) {
            $id = (string) $s['id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $section = $this->load('section_ta', $id);
            if ($section) {
                yield from $this->articleIds($section, [...$path, trim((string) $section->TITRE_TA)], $seen);
            }
        }
    }

    private function article(string $id, string $date): ?array
    {
        $x = $this->load('article', $id);
        if (! $x) {
            return null;
        }
        $m = $x->META->META_SPEC->META_ARTICLE;
        $state = trim((string) $m->ETAT);
        $from = trim((string) $m->DATE_DEBUT) ?: null;
        $until = trim((string) $m->DATE_FIN) ?: null;
        $until = $until === '2999-01-01' ? null : $until;
        if (! in_array($state, self::IN_FORCE, true) || ($until !== null && $until < $date)) {
            return null;
        }
        $html = $x->BLOC_TEXTUEL->CONTENU->asXML() ?: '';
        $text = trim(preg_replace("/[ \t]+/u", ' ', preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</p>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        $tags = [];
        foreach ($m->CALIPSOS->CALIPSO ?? [] as $c) {
            $tags[] = trim((string) $c);
        }

        return ['id' => $id, 'num' => trim((string) $m->NUM) ?: null, 'state' => $state, 'effective_from' => $from, 'effective_until' => $until,
            'topics' => array_values(array_filter($tags)), 'content' => $text];
    }

    private function load(string $kind, string $id): ?\SimpleXMLElement
    {
        $file = $this->path($kind, $id);
        if (! is_file($file)) {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_file($file, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        libxml_use_internal_errors($prev);

        return $x ?: null;
    }

    /** official layout : <kind>/KALI/<TYPE>/<5 pairs of the 10 first digits>/<ID>.xml */
    private function path(string $kind, string $id): string
    {
        if (! preg_match('/^KALI(CONT|TEXT|SCTA|ARTI)(\d{12})$/', $id, $m)) {
            return '';
        }
        $type = $m[1] === 'TEXT' ? 'TEXT' : $m[1];
        $pairs = implode('/', str_split(substr($m[2], 0, 10), 2));

        return rtrim($this->root, '/')."/{$kind}/KALI/{$type}/{$pairs}/{$id}.xml";
    }
}
