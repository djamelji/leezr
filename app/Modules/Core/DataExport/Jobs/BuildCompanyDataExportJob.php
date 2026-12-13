<?php

namespace App\Modules\Core\DataExport\Jobs;

use App\Core\DataExport\CompanyDataExport;
use App\Core\Queue\RoutesQueue;
use App\Modules\Core\DataExport\CompanyDataExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** ADR-845 — builds one company archive on the default queue (existing worker infrastructure). One attempt : a failure is reported, never retried blindly. */
class BuildCompanyDataExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RoutesQueue;

    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * ADR-974.2 (P1c-5.4b) — the identity of THIS delivery : it may claim only the request it was dispatched for. A job
     * serialised before the change has none (null) and may only claim a historical request (no token either).
     */
    public function __construct(public readonly int $exportId, public readonly ?string $dispatchToken = null)
    {
        $this->routeTo('exports'); // ADR-973 — its own profile : 30 min never outlive the reservation, other work never waits
    }

    /**
     * ADR-850 (M10) / ADR-974.2 — Laravel declares THIS DELIVERY failed (timeout, attempts exceeded after a queue
     * retry : with tries=1 a reclaimed job is never handled again). failed() runs on a freshly unserialised job : it
     * holds no attempt token, so it never touches a RUNNING build (the attempt closes itself with its token ; an
     * abandoned one is reconciled on its expired lease). It may only close a request NEVER claimed that this very
     * delivery was dispatched for — a stale or duplicated delivery cannot condemn a request served by another.
     */
    public function failed(?\Throwable $e): void
    {
        app(CompanyDataExportService::class)->failUnclaimedDelivery($this->exportId, $this->dispatchToken);
    }

    public function handle(CompanyDataExportService $service): void
    {
        $export = CompanyDataExport::with('company.market')->find($this->exportId);
        if ($export && $export->status === CompanyDataExport::PENDING) {
            $service->build($export, $this->dispatchToken, true);
        }
    }
}
