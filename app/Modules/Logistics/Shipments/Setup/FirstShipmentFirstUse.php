<?php

namespace App\Modules\Logistics\Shipments\Setup;

use App\Core\Models\Company;
use App\Core\Models\Shipment;
use App\Core\Modules\Setup\ModuleFirstUse;

/** ADR-962.7 (H2) — Shipments : the company's first shipment, the first real operation of a transport company. */
final class FirstShipmentFirstUse implements ModuleFirstUse
{
    public function key(): string
    {
        return 'first_shipment';
    }

    public function done(Company $company): bool
    {
        return Shipment::withoutGlobalScopes()->where('company_id', $company->id)->exists();
    }

    public function to(): array
    {
        return ['name' => 'company-shipments-create'];
    }

    public function permission(): string
    {
        return 'shipments.create';
    }
}
