<?php

namespace App\Core\DataExtract;

/**
 * P1c-3 (ADR-966.27) — the extraction contract v2 : what makes an archive autonomous (readable without knowing Leezr's
 * schema), understandable and verifiable. Core owns the format and its invariants ; modules declare their semantics
 * (DatasetDefinition). The v1 keys of the manifest are kept unchanged (compatibility) ; v2 only ADDS sections.
 *
 * Nothing here exposes what the recipient may not see : only DELIVERED datasets are described (a withheld one stays a
 * declared exclusion), no security identifier, no physical path, no permission detail, no person.
 */
final class ExtractManifest
{
    public const CONTRACT = 'leezr.extract';

    public const VERSION = 2;

    public const CHECKSUMS = 'SHA256SUMS';

    public const README = 'LISEZMOI.txt';

    /** how the contract evolves (documented in the archive itself) */
    public const EVOLUTION = [
        'compatible_addition' => 'a new dataset, file, column at the end, or manifest key : same contract version, the dataset schema_version increases when its columns change',
        'type_change' => 'a column changing type or format : new column key, the old one kept until the next contract version',
        'rename' => 'never in place : new key, the old one kept until the next contract version',
        'removal' => 'only with a new contract version',
        'semantic_change' => 'the meaning of an existing column is never changed silently : new key',
        'relation_change' => 'a reference changing target : new key',
    ];

    /** @param  list<DatasetDefinition>  $delivered  datasets whose production was attempted for this recipient (not withheld) */
    public static function sections(array $delivered, ExtractSink $sink, array $context): array
    {
        $byDataset = [];
        foreach ($sink->entries as $path => $e) {
            $byDataset[$e['dataset'] ?? ''][] = $path;
        }
        $fileInfo = collect($sink->files)->keyBy('path');

        return [
            'contract' => ['name' => self::CONTRACT, 'version' => self::VERSION, 'evolution' => self::EVOLUTION],
            'software_version' => (string) config('app.version', 'dev'), // Leezr's version, distinct from the format's
            'extraction' => [
                'id' => $context['id'],
                'requested_at' => $context['requested_at'],
                'generation' => ['started_at' => $context['started_at'], 'finished_at' => $context['finished_at']],
                // never claimed atomic : each dataset is read on its own, in order, during the window above
                'consistency' => 'per dataset : each dataset is read in one pass during the generation window ; the archive is NOT a transactional snapshot of the whole company — a change made during the generation may appear in a later dataset and not in an earlier one',
            ],
            'scope' => [
                'coverage' => 'the whole company, within the rights of the recipient : a complete archive does not mean every data of the company was communicated (see exclusions)',
                'recipient' => $context['recipient'],
                'period' => 'all time : no period filter (yearly files split long histories)',
            ],
            'conventions' => [
                'encoding' => 'UTF-8', 'csv_bom' => true, 'csv_separator' => ';', 'csv_quote' => '"',
                'csv_header' => 'first line : labels in the archive language ; the stable column keys are datasets[].columns[].key, same order',
                'null' => 'an empty cell',
                'formula_guard' => 'a text cell starting with = + - @ (or a tab / carriage return) is written with a leading apostrophe, so a spreadsheet never runs it as a formula : remove that apostrophe to get the value',
                'time_zone' => $context['timezone'],
                'types' => array_map(fn ($t) => $t[1], ColumnType::TYPES),
                'undeclared' => 'a column typed « undeclared » is exported as written by its module ; its format is not part of the contract yet',
                'json' => 'UTF-8, pretty-printed',
                'file_names' => 'stable paths ; yearly files suffixed _YYYY ; document files prefixed with their stable id',
            ],
            'datasets' => array_values(array_map(function (DatasetDefinition $d) use ($byDataset, $fileInfo, $context) {
                $paths = $byDataset[$d->key] ?? [];
                $listed = array_values(array_filter($paths, fn ($p) => $fileInfo->has($p)));

                return array_filter([
                    'key' => $d->key, 'module' => $d->module(), 'schema_version' => $d->schemaVersion, 'format' => $d->format,
                    // a single file names its dataset ; several files are each described below (never one file's label for all)
                    'description' => count($listed) === 1 ? ($fileInfo[$listed[0]]['description'] ?? null) : null,
                    'sensitivity' => $d->sensitivity, 'scope' => $d->scope, 'temporal_column' => $d->temporal, 'partition' => $d->partition,
                    'status' => in_array($d->part(), $context['failed'], true) ? 'failed' : 'delivered',
                    'files' => array_map(fn ($p) => array_filter(['path' => $p, 'rows' => $fileInfo[$p]['rows'] ?? null, 'period' => $fileInfo[$p]['period'] ?? null,
                        'description' => $fileInfo[$p]['description'] ?? null], fn ($v) => $v !== null), $listed),
                    'attached_files' => count($paths) - count($listed) ?: null, // stored documents copied, described by their index
                    'rows' => array_sum(array_map(fn ($p) => (int) ($fileInfo[$p]['rows'] ?? 0), $listed)),
                    'columns' => $d->format === 'csv' ? $d->columnDescriptors() : null,
                ], fn ($v) => $v !== null);
            }, $delivered)),
            'integrity' => [
                'algorithm' => 'SHA-256',
                'checksums_file' => self::CHECKSUMS,
                'covers' => 'every entry of the archive, manifest.json and '.self::README.' included, except '.self::CHECKSUMS.' itself (verify with « sha256sum -c '.self::CHECKSUMS.' »)',
                'not_a_signature' => 'a fingerprint proves that a file was not altered since it was listed ; it does not prove who produced the archive (no digital signature)',
                'files' => array_map(fn ($p, $e) => ['path' => $p, 'bytes' => $e['bytes'], 'sha256' => $e['sha256']], array_keys($sink->entries), $sink->entries),
            ],
        ];
    }

    /** the readable documentation of the archive, generated from the manifest (never a static text per dataset) */
    public static function readme(array $m): string
    {
        $l = [];
        $l[] = 'EXPORT DE DONNÉES LEEZR — '.($m['company']['name'] ?? '');
        $l[] = str_repeat('=', 60);
        $l[] = 'Contrat : '.$m['contract']['name'].' v'.$m['contract']['version'].' — logiciel Leezr '.$m['software_version'];
        $l[] = 'Extraction '.$m['extraction']['id'].', générée du '.$m['extraction']['generation']['started_at'].' au '.$m['extraction']['generation']['finished_at'];
        $l[] = 'Résultat : '.($m['outcome'] === 'complete' ? 'complète dans le périmètre de vos droits' : 'partielle (voir « missing » dans manifest.json)');
        $l[] = '';
        $l[] = 'OUVRIR LES FICHIERS';
        $l[] = '- CSV : UTF-8 avec BOM, séparateur « ; ». La première ligne porte les libellés ; les clés stables des colonnes sont dans manifest.json (datasets[].columns).';
        $l[] = '- Cellule vide = valeur absente. Une cellule texte commençant par = + - @ est précédée d\'une apostrophe (protection contre les formules) : retirez-la.';
        $l[] = '- Fuseau horaire des dates : '.$m['conventions']['time_zone'].'.';
        $l[] = '';
        $l[] = 'CONTENU ('.count($m['datasets']).' ensembles de données)';
        foreach ($m['datasets'] as $d) {
            $l[] = '- '.$d['key'].($d['status'] === 'failed' ? ' [ÉCHEC DE GÉNÉRATION]' : '').(isset($d['description']) ? ' : '.$d['description'] : '')
                .($d['files'] === [] && ! isset($d['attached_files']) ? ' — aucun fichier : pas de donnée à exporter' : '');
            foreach ($d['files'] as $f) {
                $l[] = '    '.$f['path'].' — '.($f['description'] ?? '').' ('.$f['rows'].' ligne(s))';
            }
            if (isset($d['attached_files'])) {
                $l[] = '    + '.$d['attached_files'].' fichier(s) joint(s), décrits par leur index';
            }
        }
        $l[] = '';
        $l[] = 'CE QUI N\'EST PAS INCLUS';
        foreach ($m['exclusions'] as $e) {
            $l[] = '- '.$e['what'].' : '.$e['reason'];
        }
        $l[] = '';
        $l[] = 'VÉRIFIER L\'INTÉGRITÉ';
        $l[] = '- Le fichier '.self::CHECKSUMS.' liste l\'empreinte SHA-256 de chaque fichier de l\'archive (manifest.json et ce fichier compris).';
        $l[] = '- Vérification : « sha256sum -c '.self::CHECKSUMS.' » (Linux, macOS : « shasum -a 256 -c '.self::CHECKSUMS.' »).';
        $l[] = '- Une empreinte prouve qu\'un fichier n\'a pas été modifié ; elle ne prouve pas qui a produit l\'archive (pas de signature numérique).';
        $l[] = '';
        $l[] = 'LIMITES';
        $l[] = '- '.$m['extraction']['consistency'];
        $l[] = '- '.$m['scope']['coverage'];

        return implode("\n", $l)."\n";
    }

    /** « sha256  path » lines, the format read by sha256sum -c */
    public static function checksums(array $entries): string
    {
        $lines = [];
        foreach ($entries as $path => $e) {
            $lines[] = $e['sha256'].'  '.$path;
        }

        return implode("\n", $lines)."\n";
    }
}
