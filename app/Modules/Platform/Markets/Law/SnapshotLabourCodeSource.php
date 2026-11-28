<?php

namespace App\Modules\Platform\Markets\Law;

/** ADR-925 — a dated capture of the official articles (JSON : {source, captured_at, articles: {NUM: {...}}}). */
final class SnapshotLabourCodeSource implements LabourCodeSource
{
    private array $data;

    public function __construct(string $path)
    {
        abort_unless(is_file($path), 422, 'Unknown labour code snapshot');
        $this->data = (array) json_decode((string) file_get_contents($path), true);
    }

    public function article(string $num): ?array
    {
        $a = $this->data['articles'][strtoupper($num)] ?? null;

        return ($a && ! empty($a['text'])) ? $a + ['num' => strtoupper($num)] : null;
    }

    public function name(): string
    {
        return 'snapshot:'.($this->data['captured_at'] ?? '?');
    }
}
