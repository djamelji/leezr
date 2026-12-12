<?php

namespace App\Modules\Platform\Roles\UseCases;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Platform\Models\PlatformRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpsertPlatformRoleUseCase
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(?int $id, array $validated): PlatformRole
    {
        // ADR-962.39 — editing roles never raises one's own privileges (server-side, whatever the screen shows)
        $refusal = \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::roleEditRefusal(
            auth('platform')->user(), $id === null ? null : PlatformRole::find($id), $validated,
        );
        if ($refusal) {
            throw new \Illuminate\Auth\Access\AuthorizationException($refusal);
        }

        if ($id === null) {
            return $this->create($validated);
        }

        return $this->update($id, $validated);
    }

    private function create(array $validated): PlatformRole
    {
        return DB::transaction(function () use ($validated) {
            $role = PlatformRole::create([
                'key' => $validated['key'],
                'name' => $validated['name'],
            ]);

            if (isset($validated['permissions'])) {
                $role->permissions()->sync($validated['permissions']);
            }

            $this->audit->logPlatform(
                AuditAction::ROLE_CREATED, 'platform_role', (string) $role->id,
                ['diffAfter' => $role->only('key', 'name') + ['permissions' => $role->permissions()->pluck('key')->sort()->values()->all()]],
            );

            return $role->loadCount('users')->load('permissions');
        });
    }

    private function update(int $id, array $validated): PlatformRole
    {
        $role = PlatformRole::findOrFail($id);

        if ($role->key === 'super_admin' && array_key_exists('permissions', $validated)) {
            throw ValidationException::withMessages([
                'permissions' => ['Cannot modify super_admin permissions — they are structural.'],
            ]);
        }

        return DB::transaction(function () use ($role, $validated) {
            $before = $role->only('key', 'name') + ['permissions' => $role->permissions()->pluck('key')->sort()->values()->all()];

            $fields = array_intersect_key($validated, array_flip(['key', 'name']));
            if (! empty($fields)) {
                $role->update($fields);
            }

            if (array_key_exists('permissions', $validated)) {
                $role->permissions()->sync($validated['permissions']);
                \App\Core\Devices\DeviceCoverage::afterRbacCommit(); // ADR-967.1 : proactive device suspension ; the effective control runs at every device request
            }

            $this->audit->logPlatform(
                AuditAction::ROLE_UPDATED, 'platform_role', (string) $role->id,
                ['diffBefore' => $before, 'diffAfter' => $role->only('key', 'name') + ['permissions' => $role->permissions()->pluck('key')->sort()->values()->all()]],
            );

            return $role->loadCount('users')->load('permissions');
        });
    }
}
