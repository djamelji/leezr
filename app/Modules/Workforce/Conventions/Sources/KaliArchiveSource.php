<?php

namespace App\Modules\Workforce\Conventions\Sources;

use App\Modules\Workforce\Conventions\ActivityNomenclature;

/**
 * ADR-932 — the convention catalogue read from the official KALI open-data archive (DILA, licence ouverte) on disk :
 * every convention IN FORCE (IDCC, official title, KALI identifier, Légifrance address) and the activity codes CITED by
 * its official scope (base text and attached texts : « champ d'application », opening articles), each with its article.
 * A citation is what the text says, not a ruling on a company ; codes absent from the Market nomenclature are dropped.
 * Never validates anything : new conventions enter inactive, provisions come from the text import (legal review).
 */
final class KaliArchiveSource implements ConventionSource
{
    private const IN_FORCE = ['VIGUEUR', 'VIGUEUR_ETEN', 'VIGUEUR_NON_ETEN'];

    public function __construct(private readonly KaliArchiveReader $reader, private readonly ?string $date = null) {}

    public function name(): string
    {
        return 'kali_archive';
    }

    public function available(): array
    {
        return $this->reader->available() ? ['ok' => true, 'reason' => null] : ['ok' => false, 'reason' => 'no_official_text_archive'];
    }

    public function fetch(string $marketKey, array $knownIdcc = []): iterable
    {
        $date = $this->date ?? now()->toDateString();
        $seen = [];
        foreach ($this->reader->conventions() as $c) {
            if (! in_array($c['state'], self::IN_FORCE, true) || isset($seen[$c['idcc']]) || ! ConventionIdcc::isConvention($c['idcc'])) {
                continue;
            }
            $seen[$c['idcc']] = true;
            $codes = [];
            // the most authoritative citation wins (dedicated scope text > base text > attached text) ; on a tie, a current
            // code wins over a converted one ; a citing mention wins over an excluding one
            $keep = function (string $to, array $v) use (&$codes) {
                $prev = $codes[$to] ?? null;
                $better = $prev === null || ($v['mention'] === 'cited' && $prev['mention'] === 'excluded')
                    || ($v['mention'] === $prev['mention'] && ($v['rank'] > $prev['rank'] || ($v['rank'] === $prev['rank'] && $v['via'] === null && $prev['via'] !== null)));
                if ($better) {
                    $codes[$to] = $v;
                }
            };
            foreach ($this->reader->scopeCodes($c['id'], $date) as $code => $v) {
                if (str_starts_with($code, 'previous:')) {
                    // ADR-933 : an older code converted by the official correspondence table (partial links said)
                    $old = substr($code, 9);
                    foreach (ActivityNomenclature::fromPrevious($marketKey, $old) as $to) {
                        $keep($to['code'], $v + ['via' => $old, 'partial' => $to['partial']]);
                    }
                } elseif (ActivityNomenclature::exists($marketKey, $code)) {
                    $keep($code, $v + ['via' => null, 'partial' => false]);
                }
            }
            $codes = array_map(fn ($v) => array_diff_key($v, ['rank' => 1]), $codes);
            ksort($codes);
            yield ['idcc' => $c['idcc'], 'title' => mb_substr($c['title'], 0, 500), 'short_name' => self::shortName($c['title']), 'source_ref' => $c['id'],
                'source_url' => "https://www.legifrance.gouv.fr/conv_coll/id/{$c['id']}",
                'official_scope' => ['codes' => $codes, 'reference' => 'KALI (DILA) — champ d\'application', 'as_of' => $date],
                'versions' => [], 'provisions' => []];
        }
    }

    /** « Convention collective nationale des transports routiers … du 21 décembre 1950 - Étendue … » → « Transports routiers … » */
    public static function shortName(string $title): string
    {
        $t = preg_replace('/\s+du\s+\d{1,2}(er)?\s+\S+\s+\d{4}.*$/u', '', $title);
        $t = preg_replace('/\s*[-–(].*?(étendue|révisée|mise à jour).*$/iu', '', (string) $t);
        $t = preg_replace('/^(convention\s+collective(\s+(nationale|régionale|départementale|interrégionale))?|accord\s+national)\s+(de\s+la\s+|de\s+l.|des\s+|du\s+|de\s+|d.)?/iu', '', (string) $t);
        $t = trim((string) $t) ?: $title;

        return mb_substr(mb_strtoupper(mb_substr($t, 0, 1)).mb_substr($t, 1), 0, 100);
    }
}
