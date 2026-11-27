<?php

namespace App\Modules\Workforce\Conventions\Sources;

/**
 * ADR-915 — a normalized snapshot of an official source (e.g. an extract of the KALI open data and of the published
 * activity-code correspondence), stored as a JSON file. The file must name its origin ; records without a source
 * reference are refused (never a guessed correspondence).
 *
 * File : { "origin": "...", "market_key": "FR", "generated_at": "...", "conventions": [ <records> ] }
 */
final class SnapshotFileSource implements ConventionSource
{
    private ?array $data = null;

    public function __construct(private readonly ?string $path) {}

    public function name(): string
    {
        return 'snapshot';
    }

    public function available(): array
    {
        if (! $this->path || ! is_file($this->path)) {
            return ['ok' => false, 'reason' => 'snapshot_missing'];
        }
        $data = json_decode((string) file_get_contents($this->path), true);
        if (! is_array($data) || empty($data['origin']) || ! isset($data['conventions']) || ! is_array($data['conventions'])) {
            return ['ok' => false, 'reason' => 'snapshot_invalid'];
        }
        $this->data = $data;

        return ['ok' => true, 'reason' => null];
    }

    public function fetch(string $marketKey, array $knownIdcc = []): iterable
    {
        if ($this->data === null && ! $this->available()['ok']) {
            return;
        }
        if (($this->data['market_key'] ?? null) !== $marketKey) {
            return;
        }
        foreach ($this->data['conventions'] as $r) {
            if (empty($r['idcc']) || empty($r['source_ref']) || empty($r['title'])) {
                continue; // unidentifiable at its source : ignored
            }
            if (! empty($r['activity_criteria']) && empty($r['activity_criteria']['reference'])) {
                $r['activity_criteria'] = null; // a correspondence without its source is not kept
            }
            yield $r;
        }
    }
}
