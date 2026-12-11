<?php

namespace App\Console\Commands;

use App\Core\Storage\StoredFile;
use App\Core\Storage\TenantStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-963 — reservations whose process died between the write and the confirmation. The file is there : it is
 * confirmed (counted at its actual size ; storage:reconcile shows it if no business row references it). The file is
 * not there : the reservation is cancelled. Counted bytes always describe files physically present ; nothing is deleted.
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
                if (Storage::disk($f->disk)->exists($f->path)) {
                    $storage->confirm($f, 'recovered');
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
