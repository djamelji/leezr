<?php

namespace App\Modules\Logistics\Shipments\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Models\Shipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ChangeShipmentStatus
{
    /**
     * Transition a shipment to a new status.
     *
     * ADR-807 : `$assignedToUserId` = resource rule of the « my deliveries » scope. The assignment is checked
     * on the LOCKED row, in the same transaction as the update : a reassignment between the check and the
     * write cannot let the former driver change the shipment. null = collective scope (shipments.view).
     *
     * @throws \InvalidArgumentException if transition is not allowed
     */
    public static function handle(Company $company, int $shipmentId, string $newStatus, ?int $assignedToUserId = null): Shipment
    {
        return DB::transaction(fn () => self::apply($company, $shipmentId, $newStatus, $assignedToUserId));
    }

    /** ADR-962.4 (B5) — minutes during which the driver can take back a « delivered » mark made by mistake */
    public const UNDO_DELIVERED_MINUTES = 10;

    /**
     * ADR-962.4 (B5) — a driver who tapped « delivered » by mistake takes it back : delivered → in_transit, only on a
     * shipment assigned to them, only within UNDO_DELIVERED_MINUTES of the mark. Outside that window the status is final.
     *
     * @throws \InvalidArgumentException when the window is over or the shipment is not delivered
     */
    public static function undoDelivered(Company $company, int $shipmentId, int $assignedToUserId): Shipment
    {
        return DB::transaction(function () use ($company, $shipmentId, $assignedToUserId) {
            $shipment = Shipment::where('company_id', $company->id)->forUser($assignedToUserId)->lockForUpdate()->findOrFail($shipmentId);

            if ($shipment->status !== Shipment::STATUS_DELIVERED || $shipment->updated_at->lt(now()->subMinutes(self::UNDO_DELIVERED_MINUTES))) {
                throw new \InvalidArgumentException('This delivery can no longer be taken back.');
            }

            $deliveredAt = $shipment->updated_at->toIso8601String();
            $shipment->update(['status' => Shipment::STATUS_IN_TRANSIT]);
            $shipment->load('createdBy:id,name');
            // ADR-962.4 — the « delivered » mark is taken back, never erased : who, when it had been marked, when taken back
            app(AuditLogger::class)->logCompany($company->id, 'shipment.delivered_undone', 'shipment', (string) $shipment->id, [
                'actorId' => $assignedToUserId, 'actorType' => 'user',
                'metadata' => ['from' => Shipment::STATUS_DELIVERED, 'to' => Shipment::STATUS_IN_TRANSIT, 'delivered_marked_at' => $deliveredAt],
            ]);
            self::announce($company->id, $shipment, 'shipment.status_changed', ['from' => Shipment::STATUS_DELIVERED, 'to' => Shipment::STATUS_IN_TRANSIT]);
            Log::info('shipment.status.delivered_undone', ['shipment_id' => $shipment->id, 'company_id' => $company->id, 'user_id' => $assignedToUserId]);

            return $shipment;
        });
    }

    private static function apply(Company $company, int $shipmentId, string $newStatus, ?int $assignedToUserId): Shipment
    {
        $shipment = Shipment::where('company_id', $company->id)
            ->when($assignedToUserId !== null, fn ($q) => $q->forUser($assignedToUserId)) // ADR-956
            ->lockForUpdate()
            ->findOrFail($shipmentId);

        if (!$shipment->canTransitionTo($newStatus)) {
            throw new \InvalidArgumentException(
                "Cannot transition from '{$shipment->status}' to '{$newStatus}'."
            );
        }

        $oldStatus = $shipment->status;

        $shipment->update(['status' => $newStatus]);
        $shipment->load('createdBy:id,name');
        // ADR-962.4 — every status change is a business trace (the 10-minute undo of « delivered » relies on it)
        app(AuditLogger::class)->logCompany($company->id, 'shipment.status_changed', 'shipment', (string) $shipment->id, [
            'metadata' => ['from' => $oldStatus, 'to' => $newStatus, 'assigned_scope' => $assignedToUserId !== null],
        ]);

        self::announce($company->id, $shipment, 'shipment.status_changed', ['from' => $oldStatus, 'to' => $newStatus]);
        Log::info('shipment.status.changed', [
            'shipment_id' => $shipment->id,
            'company_id' => $company->id,
            'from' => $oldStatus,
            'to' => $newStatus,
        ]);

        return $shipment;
    }

    /**
     * R2.3 (G3) — the shipments' figures refresh live where they are read (company home « Tournées », shipments list) :
     * an event in the outbox, inside the business transaction, for the holders of `shipments.view` (counts only).
     */
    public static function announce(int $companyId, Shipment $shipment, string $type, array $payload = []): void
    {
        \App\Core\Live\LiveEvents::record($companyId, $type, 'shipment', $shipment->id, null, ['permission' => 'shipments.view'], $payload + ['status' => $shipment->status]);
    }
}
