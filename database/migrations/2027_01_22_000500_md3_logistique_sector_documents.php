<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/**
 * M-D.3 fix (found by the M-E audit, U-28). TRM-0 added the logistics qualifications to the logistique
 * JobDomain in code only. The DB copy of `default_documents`, which JobdomainGate reads first, kept its
 * five earlier codes. Since K3 offers sectoral documents only where the JobDomain proposes them, logistics
 * companies stopped being offered FIMO / FCO / driver card / ADR.
 *
 * Why the absence is a non-synchronised list and not a removal: the list has been read-only for Platform since
 * ADR-797 (2026-11-16, `jobdomains.legacy_editing` off). The four codes were declared later (TRM-0), so they were
 * never in it and nobody could have taken them out.
 *
 * Guards:
 *  - if ANY of the four codes is already in the list, the list is treated as administered for these
 *    qualifications and nothing is added;
 *  - every other entry is kept exactly as it is;
 *  - each added entry carries `added_by` = MARK, and down() removes only those entries.
 */
return new class extends Migration
{
    private const MARK = 'md3_u28';

    private const CODES = [
        ['code' => 'fimo', 'order' => 22, 'required' => false],
        ['code' => 'fco', 'order' => 24, 'required' => false],
        ['code' => 'driver_card', 'order' => 26, 'required' => false],
        ['code' => 'adr_certificate', 'order' => 28, 'required' => false],
    ];

    public function up(): void
    {
        $this->apply(function (array $list) {
            $present = array_column($list, 'code');
            if (array_intersect(array_column(self::CODES, 'code'), $present) !== []) {
                return null; // administered for these qualifications: leave it alone
            }
            foreach (self::CODES as $entry) {
                $list[] = $entry + ['added_by' => self::MARK];
            }
            usort($list, fn ($a, $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));

            return $list;
        });
    }

    public function down(): void
    {
        $this->apply(fn (array $list) => array_values(array_filter($list, fn ($e) => ($e['added_by'] ?? null) !== self::MARK)));
    }

    private function apply(callable $change): void
    {
        $row = DB::table('jobdomains')->where('key', 'logistique')->first(['id', 'default_documents']);
        if (! $row || $row->default_documents === null) {
            return; // null → JobdomainGate falls back to the registry, which already lists the codes
        }
        $list = $change(json_decode($row->default_documents, true) ?: []);
        if ($list !== null) {
            DB::table('jobdomains')->where('id', $row->id)->update(['default_documents' => json_encode(array_values($list))]);
        }
    }
};
