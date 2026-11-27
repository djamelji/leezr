<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use Illuminate\Support\Facades\DB;

/**
 * ADR-916 — imports the official texts of a convention (articles in force at the date or later) from KALI. Traceable :
 * one row per article wording ; on a convention already imported, a NEW wording (amendment, new wage agreement) is a
 * detected change carrying its effective date. The first import records the texts without flooding changes.
 */
final class ConventionTextSync
{
    public function run(ConventionCollective $cc, KaliArchiveReader $reader, string $date): array
    {
        $kaliCont = $cc->source_ref ?: (preg_match('/(KALICONT\d+)/', (string) $cc->legal_source_url, $m) ? $m[1] : null);
        if (! $kaliCont || ! $reader->available()) {
            return ['status' => 'refused', 'reason' => $kaliCont ? 'archive_missing' : 'no_official_reference'];
        }
        $run = ConventionSyncRun::create(['source' => 'kali_archive', 'market_key' => $cc->market_key, 'status' => 'running', 'started_at' => now()]);
        $firstImport = ! ConventionArticle::where('convention_collective_id', $cc->id)->exists();
        $stats = ['articles' => 0, 'new' => 0, 'texts' => 0, 'changes' => 0];
        $texts = [];
        foreach ($reader->articles($kaliCont, $date) as $a) {
            $stats['articles']++;
            DB::transaction(function () use ($cc, $a, $run, $firstImport, &$stats, &$texts) {
                $hash = hash('sha256', $a['content']."\n".$a['effective_from']."\n".$a['effective_until']);
                $row = ConventionArticle::firstOrCreate(['convention_collective_id' => $cc->id, 'source' => 'kali', 'source_ref' => $a['id'], 'content_hash' => $hash],
                    ['text_ref' => $a['text_ref'], 'text_title' => mb_substr((string) $a['text_title'], 0, 500), 'num' => $a['num'] ? mb_substr($a['num'], 0, 120) : null, 'state' => $a['state'],
                        'effective_from' => $a['effective_from'], 'effective_until' => $a['effective_until'], 'content' => $a['content'], 'topics' => $a['topics'],
                        'section_path' => $a['section_path'], 'sync_run_id' => $run->id]);
                if (! $row->wasRecentlyCreated) {
                    return;
                }
                $stats['new']++;
                if (! isset($texts[$a['text_ref']])) {
                    $texts[$a['text_ref']] = true;
                    $v = ConventionVersion::firstOrCreate(['convention_collective_id' => $cc->id, 'source' => 'kali', 'source_ref' => $a['text_ref'], 'content_hash' => hash('sha256', $a['text_ref'])],
                        ['kind' => $a['text_group'] === 'Texte de base' ? 'base' : 'amendment', 'label' => mb_substr((string) $a['text_title'], 0, 255),
                            'source_url' => 'https://www.legifrance.gouv.fr/conv_coll/id/'.$a['text_ref'], 'effective_from' => $a['effective_from'], 'sync_run_id' => $run->id]);
                    $stats['texts'] += (int) $v->wasRecentlyCreated;
                }
                if (! $firstImport) {
                    ConventionChange::create(['convention_collective_id' => $cc->id, 'sync_run_id' => $run->id, 'kind' => 'amendment', 'effective_from' => $a['effective_from'],
                        'after' => ['article' => $a['id'], 'num' => $a['num'], 'text' => $a['text_title']], 'status' => 'open']);
                    $stats['changes']++;
                }
            });
        }
        $run->update(['status' => 'succeeded', 'stats' => $stats + ['first_import' => $firstImport], 'finished_at' => now()]);

        return ['status' => 'succeeded', 'run' => $run->id] + $stats;
    }
}
