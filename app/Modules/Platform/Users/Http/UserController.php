<?php

namespace App\Modules\Platform\Users\Http;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Auth\AccountSecurity;
use App\Core\Auth\PasswordPolicy;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldValidationService;
use App\Core\Fields\FieldWriteService;
use App\Modules\Platform\Users\ReadModels\UserProfileReadModel;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class UserController
{
    public function index(): JsonResponse
    {
        $users = PlatformUser::with('roles')
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($users);
    }

    public function store(Request $request): JsonResponse
    {
        $invite = $request->boolean('invite', true);

        $rules = [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|email|unique:platform_users,email',
            'invite' => 'sometimes|boolean',
            'roles' => 'sometimes|array',
            'roles.*' => 'integer|exists:platform_roles,id',
        ];

        if (! $invite) {
            $rules['password'] = ['required', 'confirmed', PasswordPolicy::rules()];
        }

        $validated = $request->validate($rules);

        if (isset($validated['roles']) && ($refusal = \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::refusal($request->user('platform'), null, [], $validated['roles']))) {
            return $refusal;
        }

        $user = PlatformUser::create([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'password' => $invite ? null : $validated['password'],
        ]);

        if (isset($validated['roles'])) {
            $user->roles()->sync($validated['roles']);
        }

        if ($invite) {
            $token = Password::broker('platform_users')->createToken($user);
            $user->sendPasswordResetNotification($token);
        }

        $message = $invite
            ? 'Platform user created. Invitation sent.'
            : 'Platform user created with password.';

        app(AuditLogger::class)->logPlatform(
            AuditAction::PLATFORM_USER_CREATED, 'platform_user', (string) $user->id,
            ['diffAfter' => $user->only('first_name', 'last_name', 'email') + ['roles' => \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::roleKeys($user)]], // ADR-962.39
        );

        return response()->json([
            'message' => $message,
            'user' => $user->load('roles'),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $user = PlatformUser::with('roles')->findOrFail($id);

        return response()->json(UserProfileReadModel::get($user));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = PlatformUser::findOrFail($id);
        $before = $user->only('first_name', 'last_name', 'email');

        $fixedRules = [
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|unique:platform_users,email,'.$user->id,
            'roles' => 'sometimes|array',
            'roles.*' => 'integer|exists:platform_roles,id',
        ];

        $dynamicRules = FieldValidationService::rules(FieldDefinition::SCOPE_PLATFORM_USER);
        $validated = $request->validate(array_merge($fixedRules, $dynamicRules));

        if (array_key_exists('roles', $validated)) {
            $current = $user->roles()->pluck('platform_roles.id')->map(fn ($v) => (int) $v)->all();
            if ($refusal = \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::refusal($request->user('platform'), $user, $current, $validated['roles'])) {
                return $refusal;
            }
        }

        $actor = $request->user('platform');
        if ($refusal = \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::protectedTargetRefusal($actor, $user, isset($validated['email']) && $validated['email'] !== $user->email)) {
            return $refusal;
        }
        $rolesBefore = \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::roleKeys($user);

        $fields = array_intersect_key($validated, array_flip(['first_name', 'last_name', 'email']));
        if (! empty($fields)) {
            $user->update($fields);
        }

        if (array_key_exists('roles', $validated)) {
            // ADR-962.39 — « last super admin » checked under a lock, in the same transaction as the change
            $superId = (int) PlatformRole::where('key', 'super_admin')->value('id');
            $removesSuper = $superId && in_array($superId, $current, true) && ! in_array($superId, array_map('intval', $validated['roles']), true);
            if ($refusal = \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::whileKeepingOneSuperAdmin($user, $removesSuper, fn () => $user->roles()->sync($validated['roles']))) {
                return $refusal;
            }
            \App\Core\Devices\DeviceCoverage::afterRbacCommit(); // ADR-967.1 : proactive device suspension ; the effective control runs at every device request
        }

        if (isset($validated['dynamic_fields'])) {
            FieldWriteService::upsert(
                $user,
                $validated['dynamic_fields'],
                FieldDefinition::SCOPE_PLATFORM_USER,
            );
        }

        app(AuditLogger::class)->logPlatform(
            AuditAction::PLATFORM_USER_UPDATED, 'platform_user', (string) $user->id,
            ['diffBefore' => $before + ['roles' => $rolesBefore], 'diffAfter' => $user->only('first_name', 'last_name', 'email') + ['roles' => \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::roleKeys($user)]], // ADR-962.39
        );

        return response()->json([
            'message' => 'Platform user updated.',
            'user' => $user->load('roles'),
        ]);
    }

    public function setPassword(Request $request, int $id): JsonResponse
    {
        $user = PlatformUser::findOrFail($id);

        if ($user->hasRole('super_admin')) {
            return response()->json(['message' => 'Cannot modify super admin credentials.'], 403);
        }

        if ($user->id === $request->user('platform')->id) {
            return response()->json(['message' => 'Cannot modify your own credentials via this endpoint.'], 403);
        }

        $request->validate([
            'password' => ['required', 'confirmed', PasswordPolicy::rules()],
        ]);

        $user->forceFill([
            'password' => $request->input('password'),
        ])->save();

        // ADR-838 — sessions of the target ended, target told, result audited (never the value)
        $ended = AccountSecurity::revokeSessions($user);
        app(AuditLogger::class)->logPlatform(
            AuditAction::PLATFORM_USER_PASSWORD_SET, 'platform_user', (string) $user->id,
            ['severity' => 'warning', 'metadata' => ['result' => 'success', 'sessions_ended' => $ended]],
        );
        AccountSecurity::notify($user, 'password_set_by_admin', 'Leezr Platform');

        return response()->json([
            'message' => 'Password set for '.$user->display_name.'.',
            'user' => $user->load('roles'),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $user = PlatformUser::with('roles')->findOrFail($id);

        if ($refusal = \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::protectedTargetRefusal(request()->user('platform'), $user, true)) {
            return $refusal;
        }

        app(AuditLogger::class)->logPlatform(
            AuditAction::PLATFORM_USER_DELETED, 'platform_user', (string) $user->id,
            ['diffBefore' => $user->only('first_name', 'last_name', 'email') + ['roles' => \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::roleKeys($user)]],
        );

        // ADR-962.39 — never the last super admin, checked under a lock
        if ($refusal = \App\Modules\Platform\Users\PlatformRoleAssignmentPolicy::whileKeepingOneSuperAdmin($user, $user->hasRole('super_admin'), fn () => $user->delete())) {
            return $refusal;
        }
        \App\Core\Devices\DeviceCoverage::afterRbacCommit(); // ADR-967.1 : proactive device suspension ; the effective control runs at every device request

        return response()->json([
            'message' => 'Platform user deleted.',
        ]);
    }
}
