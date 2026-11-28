<?php

namespace App\Modules\Workforce\Conventions\Sources;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/**
 * ADR-933 — the FRESHNESS of the official KALI archive. DILA publishes a full edition (Freemium_kali_global_*) and daily
 * increments (KALI_<stamp>.tar.gz : changed files under …/kali/global, plus a list of deleted files). This class lists the
 * published editions, says how far the local archive is behind, and — only where `conventions.kali_updates.enabled` (GO
 * per environment) — downloads and applies the pending increments in order. The applied editions are recorded next to
 * the archive (`.edition.json`) : the « installed edition » is a fact, not a configuration value.
 */
final class KaliEditions
{
    public function __construct(private readonly string $root, private readonly string $index, private readonly ?string $fallbackEdition = null) {}

    public static function make(): self
    {
        return new self((string) config('conventions.kali_archive'), (string) config('conventions.kali_updates.index'), config('conventions.kali_archive_edition'));
    }

    /** @return array{edition: ?string, applied: list<string>} */
    public function installed(): array
    {
        $file = $this->marker();
        $m = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];

        return ['edition' => $m['edition'] ?? $this->fallbackEdition, 'applied' => (array) ($m['applied'] ?? [])];
    }

    /** @return list<array{name: string, kind: string, stamp: string}> the editions published, oldest first */
    public function published(): array
    {
        $html = Http::timeout(30)->retry(2, 2000)->get($this->index)->throw()->body();
        preg_match_all('/(Freemium_kali_global_|KALI_)(\d{8})-(\d{6})\.tar\.gz/', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $out[$x[0]] = ['name' => $x[0], 'kind' => $x[1] === 'KALI_' ? 'delta' : 'global',
                'stamp' => Carbon::createFromFormat('YmdHis', $x[2].$x[3], 'Europe/Paris')->toIso8601String()];
        }

        return collect($out)->sortBy('stamp')->values()->all();
    }

    /** @return array{installed: ?string, latest: ?string, pending: list<string>, checked_at: string} */
    public function freshness(?array $published = null): array
    {
        $published ??= $this->published();
        $installed = $this->installed();
        $since = $installed['edition'] ? Carbon::parse($installed['edition'])->endOfDay() : null;
        $pending = collect($published)->where('kind', 'delta')
            ->filter(fn ($e) => ! in_array($e['name'], $installed['applied'], true) && ($since === null || Carbon::parse($e['stamp'])->gt($since)))->pluck('name')->values()->all();

        return ['installed' => $installed['edition'], 'latest' => collect($published)->last()['stamp'] ?? null, 'pending' => $pending, 'checked_at' => now()->toIso8601String()];
    }

    /** downloads and applies the pending increments, oldest first ; stops at the first failure (never a partial edition) */
    public function update(): array
    {
        $fresh = $this->freshness();
        $applied = [];
        foreach ($fresh['pending'] as $name) {
            $this->apply($name);
            $applied[] = $name;
        }

        return ['status' => 'succeeded', 'applied' => $applied, 'installed' => $this->installed()['edition'], 'latest' => $fresh['latest']];
    }

    public function apply(string $name, ?string $localFile = null): void
    {
        abort_unless((bool) preg_match('/^KALI_(\d{8})-(\d{6})\.tar\.gz$/', $name, $m), 422, 'Not a KALI increment');
        $tmp = storage_path('app/kali/tmp-'.$m[1].$m[2]);
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp);
        try {
            $archive = $localFile ?? "$tmp/$name";
            if ($localFile === null) {
                Http::timeout(600)->retry(2, 5000)->sink($archive)->get(rtrim($this->index, '/').'/'.$name)->throw();
            }
            Process::timeout(900)->run(['tar', '-xzf', $archive, '-C', $tmp, '--no-same-owner'])->throw();
            // changed files : every …/kali/global tree of the increment is copied over the archive
            foreach ($this->globals($tmp) as $dir) {
                File::copyDirectory($dir, $this->root);
            }
            // deleted files : « liste_suppression_*.dat », one path per line, relative to …/kali/global
            foreach (File::allFiles($tmp) as $f) {
                if (str_starts_with($f->getFilename(), 'liste_suppression')) {
                    foreach (file($f->getPathname(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                        $rel = preg_replace('#^.*?kali/global/#', '', trim($line));
                        if ($rel !== '' && ! str_contains($rel, '..') && is_file($target = rtrim($this->root, '/').'/'.$rel.(str_ends_with($rel, '.xml') ? '' : '.xml'))) {
                            unlink($target);
                        }
                    }
                }
            }
            $installed = $this->installed();
            file_put_contents($this->marker(), json_encode(['edition' => Carbon::createFromFormat('YmdHis', $m[1].$m[2], 'Europe/Paris')->toDateString(),
                'applied' => array_values(array_unique([...$installed['applied'], $name]))], JSON_PRETTY_PRINT));
        } finally {
            File::deleteDirectory($tmp);
        }
    }

    /** @return list<string> */
    private function globals(string $dir): array
    {
        return collect(File::directories($dir))->flatMap(fn ($d) => basename($d) === 'global' && basename(dirname($d)) === 'kali' ? [$d] : $this->globals($d))->values()->all();
    }

    private function marker(): string
    {
        return dirname(rtrim($this->root, '/')).'/.edition.json'; // next to …/global, outside the official tree
    }
}
