<?php

namespace App\Console\Commands;

use App\Core\Storage\StoredFile;
use App\Core\Storage\StoredFileReferences;
use App\Core\Storage\TenantStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-963 — reservations whose process died between the write and the confirmation (a reservation expires after
 * TenantStorage::RESERVATION_MINUTES, far beyond a copy : heavy processing happens BEFORE the reservation, so an expired
 * one belongs to no live process). Complete file → confirmed at its actual size ; partial or absent → cancelled.
 */
class StorageReservationsRecoverCommand extends Command
{
    protected $signature = 'storage:reservations-recover';

    protected $description = 'Confirm or cancel storage reservations abandoned by an interrupted upload';

    public function handle(TenantStorage $storage): int
    {
        $confirmed = $cancelled = 0;
        StoredFile::query()->where('status', 'reserved')->where('reserved_until', '<', now())->orderBy('id')->limit(500)->get()
            ->each(function (StoredFile $f) use ($storage, &$confirmed, &$cancelled) {
                // the reserved path only ever holds a COMPLETE file (written as .part, then renamed) : a lone .part is
                // a partial write → cancelled. A complete file no business row references (the process died before
                // recording its document) occupies the disk but is never billed : registered out of quota, reported
                // by storage:reconcile as file_without_reference, and inaccessible (no document points to it).
                if (Storage::disk($f->disk)->exists($f->path)) {
                    $storage->confirm($f, 'recovered', StoredFileReferences::count($f->path) > 0 ? null : false);
                    $confirmed++;
                } else {
                    $storage->cancel($f);
                    $cancelled++;
                }
            });
        $this->info("Reservations recovered: {$confirmed} confirmed, {$cancelled} cancelled.");

        return self::SUCCESS;
    }
}
