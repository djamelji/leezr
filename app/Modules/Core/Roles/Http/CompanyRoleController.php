<?php

namespace App\Modules\Core\Roles\Http;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Company\RBAC\MembershipSecurityPolicy;
use App\Core\RBAC\PermissionCatalogBuilder;
use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Realtime\PublishesRealtimeEvents;
use App\Core\Security\SecurityDetector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CompanyRoleController extends Controller
{
    use PublishesRealtimeEvents;
    public function index(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        $roles = CompanyRole::where('company_id', $company->id)
            ->withCount('memberships')
            ->with('permissions')
            ->orderBy('key')
            ->get()
            // ADR-808.1 : attributed but pending confirmation (never shown as effective)
            ->each(fn (CompanyRole $r) => $r->setAttribute('pending_permissions', array_values(array_intersect(
                \App\Core\Modules\Setup\PendingModuleAccess::suspendedFor($r), $r->permissions->pluck('key')->all()))));

        $basic = CompanyRole::defaultAccess($company->id)?->id; // ADR-962.67 : the basic access role, preselected when giving access
        $roles->each(fn (CompanyRole $r) => $r->setAttribute('is_default_access', $r->id === $basic));

        return response()->json(['roles' => $roles]);
    }

    /** ADR-808.1 — confirm a role's pending rights (all modules, or one), through the delegation policy. */
    public function confirmPending(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $role = CompanyRole::where('company_id', $company->id)->findOrFail($id);
        $module = $request->validate(['module' => 'nullable|string|max:100'])['module'] ?? null;
        $out = \App\Core\Modules\Setup\PendingModuleAccess::confirm($company, $request->user(), $module, $role->id, 'role_editor');
        if (! $out['confirmed'] && $out['refused']) {
            abort(422, 'Not allowed: '.$out['refused'][0]['code']);
        }

        return response()->json($out + ['pending_permissions' => \App\Core\Modules\Setup\PendingModuleAccess::suspendedFor($role->fresh())]);
    }

    public function permissionCatalog(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        return response()->json(
            PermissionCatalogBuilder::build('company', $company)
        );
    }

    public function store(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'is_administrative' => 'sometimes|boolean',
            'permissions' => 'sometimes|array',
            'permissions.*' => 'integer|exists:company_permissions,id',
            'field_config' => 'sometimes|nullable|array',
            'doc_config' => 'sometimes|nullable|array',
        ]);

        // Auto-generate key from name with collision handling
        $baseKey = Str::slug($validated['name'], '_');
        $key = $baseKey;
        $suffix = 2;

        while (CompanyRole::where('company_id', $company->id)->where('key', $key)->exists()) {
            $key = $baseKey.'_'.$suffix;
            $suffix++;
        }

        // ADR-803.1 — same delegation policy as every other path (checked BEFORE creating anything).
        if (! empty($validated['permissions'])) {
            $draft = new CompanyRole(['company_id' => $company->id, 'key' => $key, 'is_administrative' => $validated['is_administrative'] ?? false]);
            $this->guardPermissions($company, $draft, [], $validated['permissions'], $request);
        }

        $role = CompanyRole::create([
            'company_id' => $company->id,
            'key' => $key,
            'name' => $validated['name'],
            'is_administrative' => $validated['is_administrative'] ?? false,
            'field_config' => $validated['field_config'] ?? null,
            'doc_config' => $validated['doc_config'] ?? null,
        ]);

        if (isset($validated['permissions'])) {
            $role->syncPermissionsSafe($validated['permissions']);
        }

        // ADR-125: publish after mutation
        $this->publishDomainEvent('rbac.changed', $company->id, ['action' => 'role_created', 'role_id' => $role->id]);

        // ADR-130: audit log
        app(AuditLogger::class)->logCompany($company->id, AuditAction::ROLE_CREATED, 'role', (string) $role->id, [
            'diffAfter' => $role->toArray(),
        ]);

        // ADR-129: detect mass role changes
        SecurityDetector::check('mass.role_changes', "user:{$request->user()->id}", $company->id, null, ['company_user_id' => $request->user()->id]); // ADR-969.14 — actor_id is a Platform operator

        return response()->json([
            'message' => 'Role created.',
            'role' => $role->loadCount('memberships')->load('permissions'),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $role = CompanyRole::where('company_id', $company->id)->findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:100',
            'is_administrative' => 'sometimes|boolean',
            'permissions' => 'sometimes|array',
            'permissions.*' => 'integer|exists:company_permissions,id',
            'field_config' => 'sometimes|nullable|array',
            'doc_config' => 'sometimes|nullable|array',
        ]);

        $wasAdministrative = $role->is_administrative;

        // ADR-803.1 — the delegation policy sees the EFFECTIVE diff (incl. admin rights stripped by a switch to
        // operational), before anything is written. Same rules as the module assistant and any direct API call.
        $currentIds = $role->permissions()->pluck('company_permissions.id')->all();
        $targetIds = $validated['permissions'] ?? $currentIds;
        if (($validated['is_administrative'] ?? $wasAdministrative) === false) {
            $targetIds = CompanyPermission::whereIn('id', $targetIds)->where('is_admin', false)->pluck('id')->all();
        }
        $this->guardPermissions($company, (clone $role)->forceFill(['is_administrative' => $validated['is_administrative'] ?? $wasAdministrative]), $currentIds, $targetIds, $request);

        $fields = array_intersect_key($validated, array_flip(['name', 'is_administrative', 'field_config', 'doc_config']));
        if (!empty($fields)) {
            $role->update($fields);
        }

        // Invariant: operational role cannot have admin permissions.
        // When transitioning management→operational, strip admin perms
        // even if the client didn't send a permissions array.
        $transitionedToOperational = $wasAdministrative
            && isset($validated['is_administrative'])
            && !$validated['is_administrative'];

        if (array_key_exists('permissions', $validated)) {
            $role->syncPermissionsSafe($validated['permissions']);
        } elseif ($transitionedToOperational) {
            $currentIds = $role->permissions()->pluck('company_permissions.id')->toArray();
            $safeIds = CompanyPermission::whereIn('id', $currentIds)
                ->where('is_admin', false)
                ->pluck('id')
                ->toArray();

            $role->permissions()->sync($safeIds);
        }

        // ADR-125: publish after mutation
        $this->publishDomainEvent('rbac.changed', $company->id, ['action' => 'role_updated', 'role_id' => $role->id]);

        // ADR-130: audit log
        app(AuditLogger::class)->logCompany($company->id, AuditAction::ROLE_UPDATED, 'role', (string) $role->id);

        // ADR-129: detect mass role changes
        SecurityDetector::check('mass.role_changes', "user:{$request->user()->id}", $company->id, null, ['company_user_id' => $request->user()->id]); // ADR-969.14 — actor_id is a Platform operator

        return response()->json([
            'message' => 'Role updated.',
            'role' => $role->loadCount('memberships')->load('permissions'),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $role = CompanyRole::where('company_id', $company->id)
            ->withCount('memberships')
            ->findOrFail($id);

        if ($role->is_system) {
            return response()->json([
                'message' => 'Cannot delete a system role.',
            ], 409);
        }

        if ($role->memberships_count > 0) {
            return response()->json([
                'message' => "Cannot delete role '{$role->name}' — {$role->memberships_count} member(s) attached.",
            ], 422);
        }

        $role->delete();

        // ADR-125: publish after mutation
        $this->publishDomainEvent('rbac.changed', $company->id, ['action' => 'role_deleted', 'role_id' => $id]);

        // ADR-130: audit log
        app(AuditLogger::class)->logCompany($company->id, AuditAction::ROLE_DELETED, 'role', (string) $id);

        // ADR-129: detect mass role changes
        SecurityDetector::check('mass.role_changes', "user:{$request->user()->id}", $company->id, null, ['company_user_id' => $request->user()->id]); // ADR-969.14 — actor_id is a Platform operator

        return response()->json([
            'message' => 'Role deleted.',
        ]);
    }

    /** ADR-803.1 — delegation check on the effective diff of permission ids (422 with a readable reason). */
    private function guardPermissions($company, CompanyRole $role, array $currentIds, array $targetIds, Request $request): void
    {
        $keys = fn (array $ids) => CompanyPermission::whereIn('id', $ids)->pluck('key')->all();
        MembershipSecurityPolicy::assertCanChangeRolePermissions($company, $role,
            $keys(array_diff($targetIds, $currentIds)), $keys(array_diff($currentIds, $targetIds)), $request->user());
    }
}
