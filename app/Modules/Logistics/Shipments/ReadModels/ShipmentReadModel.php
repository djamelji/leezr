<?php

namespace App\Modules\Logistics\Shipments\ReadModels;

use App\Core\Models\Company;
use App\Core\Models\Shipment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ShipmentReadModel
{
    /**
     * Paginated list of shipments for a company with optional filters.
     */
    public static function list(
        Company $company,
        ?string $status = null,
        ?string $search = null,
        ?int $assignedToUserId = null,
        int $perPage = 15,
        bool $unassignedOnly = false,
    ): LengthAwarePaginator {
        $query = Shipment::where('company_id', $company->id)
            ->with('createdBy:id,first_name,last_name', 'assignedTo:id,first_name,last_name', 'assignedEmployee')
            ->orderByDesc('created_at');

        if ($status) {
            $query->where('status', $status);
        }

        if ($search) {
            $query->where('reference', 'like', "%{$search}%");
        }

        if ($unassignedOnly) { // ADR-956 — same definition as the home counter « Expéditions à affecter »
            $query->unassigned()->whereNotIn('status', [Shipment::STATUS_DELIVERED, Shipment::STATUS_CANCELED]);
        }

        if ($assignedToUserId !== null) {
            $query->forUser($assignedToUserId); // ADR-956 : the account or its person
        }

        $page = $query->paginate($perPage);
        self::present($company, $page->getCollection());

        return $page;
    }

    /**
     * ADR-956 — what is shown of an assignment : the PERSON (employee, with or without an account ; else the legacy
     * account) as `assigned_to` {display_name, employee_id, user_id, has_account}, the driver identifier READ from the
     * company's field bound to the module need (ADR-820, never copied) and the company's zone (times are shown in it).
     */
    public static function present(Company $company, iterable $shipments): void
    {
        $needs = new \App\Core\Modules\Data\ModuleDataNeeds($company);
        $bound = (bool) $needs->mapping('logistics_shipments', 'driver_identifier');
        $zone = \App\Core\Workforce\ShiftTime::companyZone($company->id);
        foreach ($shipments as $s) {
            $e = $s->assignedEmployee;
            $u = $s->assignedTo;
            $person = $e ? ['display_name' => trim($e->first_name.' '.$e->last_name), 'employee_id' => $e->id, 'user_id' => $e->user_id, 'has_account' => $e->user_id !== null]
                : ($u ? ['display_name' => $u->display_name, 'employee_id' => null, 'user_id' => $u->id, 'has_account' => true] : null);
            $s->unsetRelation('assignedTo')->unsetRelation('assignedEmployee');
            $s->setAttribute('assigned_to', $person);
            $s->setAttribute('timezone', $zone);
            if ($bound) {
                $s->setAttribute('driver_identifier', $e ? $needs->valueForEmployee('logistics_shipments', 'driver_identifier', $e)
                    : ($u ? $needs->valueFor('logistics_shipments', 'driver_identifier', (int) $u->id) : null));
            }
        }
    }

    /**
     * ADR-822 — people who can receive a shipment, with the driver identifier the company bound to the module
     * need (read, never copied). `identifier_required` is true only once the company bound the need : a missing
     * value then blocks ONLY the assignment of that person (ModuleDataNeeds::assertAvailable), nothing else.
     *
     * @return array{identifier_required: bool, identifier_label: ?string, people: list<array{user_id: int, name: string, role: ?string, driver_identifier: ?string}>}
     */
    public static function assignees(Company $company): array
    {
        $needs = new \App\Core\Modules\Data\ModuleDataNeeds($company);
        $mapping = $needs->mapping('logistics_shipments', 'driver_identifier');
        // ADR-956 — the PEOPLE of the company (employees, with or without an account), those on the planning today first ;
        // then the members without an employee record (legacy, owner excluded as before)
        $employees = \App\Core\Workforce\Employee::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereNotIn('status', [\App\Core\Workforce\Employee::STATUS_TERMINATED, \App\Core\Workforce\Employee::STATUS_INACTIVE])
            ->with('jobRole:id,title')->get();
        $today = now(\App\Core\Workforce\ShiftTime::companyZone($company->id))->toDateString();
        $onShift = \Illuminate\Support\Facades\DB::table('workforce_shifts')->where('company_id', $company->id)->whereDate('date', $today)
            ->whereNull('cancelled_at')->whereIn('employee_id', $employees->pluck('id'))->pluck('employee_id')->flip();
        $field = $mapping ? \App\Core\Fields\FieldDefinition::find($mapping->field_definition_id) : null;
        $raw = $field && $employees->isNotEmpty() ? (new \App\Core\Fields\EmployeeFieldStore($company))->rawValues($employees, [$field->code]) : [];
        $value = fn ($id) => ($v = $raw[$id][$field?->code] ?? null) === null || $v === '' ? null : (string) $v;

        $people = $employees->map(fn ($e) => ['key' => 'e:'.$e->id, 'employee_id' => $e->id, 'user_id' => $e->user_id, 'name' => trim($e->first_name.' '.$e->last_name),
            'role' => $e->jobRole?->title, 'has_account' => $e->user_id !== null, 'on_shift_today' => $onShift->has($e->id), 'driver_identifier' => $value($e->id)]);
        $linked = $employees->pluck('user_id')->filter()->all();
        $members = \App\Core\Models\Membership::where('company_id', $company->id)->whereNotIn('user_id', $linked ?: [-1])
            ->with(['user:id,first_name,last_name,email', 'companyRole:id,name'])->get()->filter(fn ($m) => $m->user && $m->role !== 'owner')
            ->map(fn ($m) => ['key' => 'u:'.$m->user_id, 'employee_id' => null, 'user_id' => $m->user_id, 'name' => $m->user->display_name,
                'role' => $m->companyRole?->name, 'has_account' => true, 'on_shift_today' => false, 'driver_identifier' => null]);

        return [
            'identifier_required' => (bool) $mapping,
            'identifier_label' => $field?->resolvedLabel(app()->getLocale()),
            'people' => $people->concat($members)->sortBy([['on_shift_today', 'desc'], ['name', 'asc']])->values()->all(),
        ];
    }

    /**
     * Single shipment by ID, scoped to company.
     */
    public static function find(Company $company, int $id): Shipment
    {
        $shipment = Shipment::where('company_id', $company->id)
            ->with('createdBy:id,first_name,last_name', 'assignedTo:id,first_name,last_name', 'assignedEmployee')
            ->findOrFail($id);
        self::present($company, [$shipment]);

        return $shipment;
    }
}
