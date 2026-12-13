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

    /**
     * ADR-974.4 (P1c-5.5) — a multi-volume extraction : contract v3 = v2 + « volumes » (the independent data volumes, their
     * size and SHA-256) + parts of large CSV files (files[].part) ; the manifest lives in index.zip. A single-volume
     * extraction stays v2, unchanged.
     */
    public const VERSION_MULTI = 3;

    public const INDEX = 'index.zip';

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
        $inArchive = fn (string $pattern) => collect(array_keys($sink->entries))->contains(fn ($p) => DatasetDefinition::pathMatches($pattern, $p));

        return [
            // P1c-3 bis : the language of every readable text of this archive (labels, descriptions, LISEZMOI) — never of a key or a value
            'language' => ['code' => ExtractText::language(), 'source' => ExtractText::SOURCE,
                'fallback' => ExtractText::t('manifest.language_fallback', 'a text not translated in this language is written in English (the source language)'),
                'never_translated' => ExtractText::t('manifest.never_translated', 'keys, codes, identifiers, types, file paths and the values of the data')],
            'contract' => ['name' => self::CONTRACT, 'version' => $context['version'] ?? self::VERSION, 'evolution' => array_combine(array_keys(self::EVOLUTION), array_map(fn ($k, $v) => ExtractText::t("evolution.$k", $v), array_keys(self::EVOLUTION), self::EVOLUTION))],
            'software_version' => (string) config('app.version', 'dev'), // Leezr's version, distinct from the format's
            'extraction' => [
                'id' => $context['id'],
                'requested_at' => $context['requested_at'],
                'generation' => ['started_at' => $context['started_at'], 'finished_at' => $context['finished_at']],
                // never claimed atomic : each dataset is read on its own, in order, during the window above
                'consistency' => ExtractText::t('manifest.consistency', 'per dataset : each dataset is read in one pass during the generation window ; the archive is NOT a transactional snapshot of the whole company — a change made during the generation may appear in a later dataset and not in an earlier one'),
            ],
            'scope' => [
                'coverage' => ExtractText::t('manifest.coverage', 'the whole company, within the rights of the recipient : a complete archive does not mean every data of the company was communicated (see exclusions)'),
                'recipient' => $context['recipient'],
                'period' => ExtractText::t('manifest.period', 'all time : no period filter (yearly files split long histories)'),
            ],
            'conventions' => [
                'encoding' => 'UTF-8', 'csv_bom' => true, 'csv_separator' => ';', 'csv_quote' => '"',
                'csv_header' => ExtractText::t('manifest.csv_header', 'first line : labels in the archive language ; the stable column keys are datasets[].files[].columns[].key, same order'),
                'null' => ExtractText::t('manifest.null', 'an empty cell'),
                'formula_guard' => ExtractText::t('manifest.formula_guard', 'a text cell starting with = + - @ (or a tab / carriage return) is written with a leading apostrophe, so a spreadsheet never runs it as a formula : remove that apostrophe to get the value'),
                'time_zone' => $context['timezone'],
                'types' => array_combine(array_keys(ColumnType::TYPES), array_map(fn ($t) => ColumnType::text($t), array_keys(ColumnType::TYPES))),
                'undeclared' => ExtractText::t('manifest.undeclared', 'a column typed « undeclared » is exported as written by its module ; its format is not part of the contract yet'),
                'employee_key' => ExtractText::t('manifest.employee_key', 'an employee is referred to by its employee number, or « #<technical id> » when the company gave none (the number is optional) : the same key in workforce/employees.csv and in every file'),
                'relations' => [
                    'references' => ExtractText::t('manifest.relations.references', 'the « path.csv#column » whose value this column holds (a stable key, never a translated label)'),
                    'where' => ExtractText::t('manifest.relations.where', 'the target key is unique only with this qualifier : target column => constant, or => {column} : the value of that column on the same row'),
                    'cardinality' => ExtractText::t('manifest.relations.cardinality', 'many_to_one : one record of the target ; many_to_many : a list column, each item one record of the target'),
                    'optional' => ExtractText::t('manifest.relations.optional', 'true : an empty cell refers to nothing'),
                    'target_in_archive' => ExtractText::t('manifest.relations.target_in_archive', 'false : the target file is not in this archive (dataset not delivered to this recipient, or no data) — the value stays a stable key, to match against another extraction ; it is never resolved here'),
                    'resolves' => ExtractText::t('manifest.relations.resolves', 'always : every value is a row of the target when the target file is in the archive ; unless_withheld : the target row may have been withheld from this recipient (counted in exclusions) — the key stays ; unless_deleted : a soft reference (by design, no foreign key) may name a record deleted since — kept as recorded'),
                    'target_exported' => ExtractText::t('manifest.relations.target_exported', 'false : the target is an internal record no dataset exports (entity named) — the value only correlates rows of this archive'),
                ],
                'json' => ExtractText::t('manifest.json', 'UTF-8, pretty-printed'),
                'file_names' => ExtractText::t('manifest.file_names', 'stable paths ; yearly files suffixed _YYYY ; document files prefixed with their stable id'),
            ],
            'datasets' => array_values(array_map(function (DatasetDefinition $d) use ($byDataset, $fileInfo, $context, $sink, $inArchive) {
                $paths = $byDataset[$d->key] ?? [];
                $listed = array_values(array_filter($paths, fn ($p) => $fileInfo->has($p)));

                return array_filter([
                    'key' => $d->key, 'module' => $d->module(), 'schema_version' => $d->schemaVersion, 'format' => $d->format,
                    // a single file names its dataset ; several files are each described below (never one file's label for all)
                    'description' => count($listed) === 1 ? ($fileInfo[$listed[0]]['description'] ?? null) : null,
                    'sensitivity' => $d->sensitivity, 'scope' => $d->scope, 'temporal_column' => $d->temporal, 'partition' => $d->partition,
                    'status' => in_array($d->part(), $context['failed'], true) ? 'failed' : 'delivered',
                    // each file describes its own columns, in header order (a key may mean another thing in another file)
                    'files' => array_map(fn ($p) => array_filter(['path' => $p, 'rows' => $fileInfo[$p]['rows'] ?? null, 'period' => $fileInfo[$p]['period'] ?? null,
                        'part' => $fileInfo[$p]['part'] ?? null, // v3 : one part of a CSV cut by size
                        'description' => $fileInfo[$p]['description'] ?? null,
                        'columns' => isset($sink->columnsOf[$p]) ? $d->fileColumnDescriptors($p, $sink->columnsOf[$p], $inArchive) : null], fn ($v) => $v !== null), $listed),
                    'attached_files' => count($paths) - count($listed) ?: null, // stored documents copied, described by their index
                    'rows' => array_sum(array_map(fn ($p) => (int) ($fileInfo[$p]['rows'] ?? 0), $listed)),
                ], fn ($v) => $v !== null);
            }, $delivered)),
            'integrity' => [
                'algorithm' => 'SHA-256',
                'checksums_file' => self::CHECKSUMS,
                'covers' => ExtractText::t('manifest.covers', 'every entry of the archive, manifest.json and :readme included, except :sums itself (verify with « sha256sum -c :sums » or « shasum -a 256 -c :sums »)', ['readme' => self::README, 'sums' => self::CHECKSUMS]),
                'not_a_signature' => ExtractText::t('manifest.not_a_signature', 'a fingerprint proves that a file was not altered since it was listed ; it does not prove who produced the archive (no digital signature)'),
                'files' => array_map(fn ($p, $e) => ['path' => $p, 'bytes' => $e['bytes'], 'sha256' => $e['sha256']], array_keys($sink->entries), $sink->entries),
            ],
        ];
    }

    /** the readable documentation of the archive, generated from the manifest (never a static text per dataset), in the archive language */
    public static function readme(array $m): string
    {
        $t = fn (string $k, string $en, array $p = []) => ExtractText::t("readme.$k", $en, $p);
        $l = [];
        $l[] = $t('title', 'LEEZR DATA EXPORT — :company', ['company' => $m['company']['name'] ?? '']);
        $l[] = str_repeat('=', 60);
        $l[] = $t('contract', 'Contract: :name v:version — Leezr software :software', ['name' => $m['contract']['name'], 'version' => $m['contract']['version'], 'software' => $m['software_version']]);
        $l[] = $t('generation', 'Extraction :id, generated from :from to :to', ['id' => $m['extraction']['id'], 'from' => $m['extraction']['generation']['started_at'], 'to' => $m['extraction']['generation']['finished_at']]);
        $l[] = $m['outcome'] === 'complete' ? $t('complete', 'Result: complete within the scope of your rights') : $t('partial', 'Result: partial (see « missing » in manifest.json)');
        $l[] = $t('language', 'Language of this archive: :code (keys, codes and values are never translated)', ['code' => $m['language']['code'] ?? ExtractText::language()]);
        $l[] = '';
        $l[] = $t('open', 'OPENING THE FILES');
        $l[] = $t('open_csv', '- CSV: UTF-8 with BOM, separator « ; ». The first line holds the labels; the stable column keys, their type and their relations are in manifest.json (datasets[].files[].columns).');
        $l[] = $t('open_null', '- An empty cell = no value. A text cell starting with = + - @ is preceded by an apostrophe (formula protection): remove it.');
        $l[] = $t('open_tz', '- Time zone of the company: :tz. Each date column says in manifest.json whether it is UTC, company time or the row\'s own time zone.', ['tz' => $m['conventions']['time_zone']]);
        $l[] = '';
        $l[] = $t('content', 'CONTENT (:count datasets)', ['count' => count($m['datasets'])]);
        foreach ($m['datasets'] as $d) {
            $l[] = '- '.$d['key'].($d['status'] === 'failed' ? ' '.$t('failed', '[GENERATION FAILED]') : '').(isset($d['description']) ? ' : '.$d['description'] : '')
                .($d['files'] === [] && ! isset($d['attached_files']) ? ' — '.$t('no_file', 'no file: no data to export') : '');
            foreach ($d['files'] as $f) {
                $l[] = '    '.$f['path'].' — '.($f['description'] ?? '').' ('.$t('rows', ':count row(s)', ['count' => $f['rows']]).')';
            }
            if (isset($d['attached_files'])) {
                $l[] = '    + '.$t('attached', ':count attached file(s), described by their index', ['count' => $d['attached_files']]);
            }
        }
        $l[] = '';
        $l[] = $t('excluded', 'WHAT IS NOT INCLUDED');
        foreach ($m['exclusions'] as $e) {
            $l[] = '- '.$e['what'].' : '.$e['reason'];
        }
        if (isset($m['volumes'])) {
            $l[] = '';
            $l[] = $t('volumes', 'VOLUMES (:count archives + :index)', ['count' => count($m['volumes']['data']), 'index' => self::INDEX]);
            $l[] = $t('volumes_how', '- This extraction is made of independent ZIP archives. Extract EVERY volume and :index into the SAME folder: together they rebuild the whole extraction.', ['index' => self::INDEX]);
            foreach ($m['volumes']['data'] as $v) {
                $l[] = '    '.$v['name'].' — '.$t('volume_line', ':entries file(s), :bytes bytes, SHA-256 :sha', ['entries' => $v['entries'], 'bytes' => $v['bytes'], 'sha' => $v['sha256']]);
            }
            $l[] = $t('volumes_check', '- Each volume can be checked alone, once extracted: « shasum -a 256 -c :dir/volume-NNN/SHA256SUMS » (from the extraction folder).', ['dir' => ArchiveVolumes::INTEGRITY_DIR]);
            $l[] = $t('volumes_parts', '- A large CSV is cut into parts (name.part-0001.csv…): each part is a complete CSV with the same header; read them in order.');
        }
        $l[] = '';
        $l[] = $t('integrity', 'CHECKING INTEGRITY');
        $l[] = $t('integrity_file', '- The file :sums lists the SHA-256 fingerprint of every file of the archive (manifest.json and this file included).', ['sums' => self::CHECKSUMS]);
        $l[] = $t('integrity_cmd', '- Check: « sha256sum -c :sums » (Linux), « shasum -a 256 -c :sums » (macOS). Run it in the folder where the archive was extracted.', ['sums' => self::CHECKSUMS]);
        $l[] = $t('integrity_limit', '- A fingerprint proves that a file was not altered; it does not prove who produced the archive (no digital signature).');
        $l[] = '';
        $l[] = $t('limits', 'LIMITS');
        $l[] = '- '.$m['extraction']['consistency'];
        $l[] = '- '.$m['scope']['coverage'];

        return implode("\n", $l)."\n";
    }

    /** ADR-974.4 — the identification of one data volume (in _integrity/volume-NNN/VOLUME.txt) */
    public static function volumeText(int $number, int $entries): string
    {
        return implode("\n", [
            self::CONTRACT.' v'.self::VERSION_MULTI,
            ExtractText::t('volume.number', 'Volume :n of a multi-volume extraction (the list of volumes is in :index).', ['n' => sprintf('%03d', $number), 'index' => self::INDEX]),
            ExtractText::t('volume.entries', ':count file(s) in this volume, listed with their SHA-256 in SHA256SUMS next to this file.', ['count' => $entries]),
        ])."\n";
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
