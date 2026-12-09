<?php

namespace App\Modules\Core\Documents\Support;

use App\Core\Documents\DocumentSubject;
use App\Core\Documents\Services\PersonDocumentContinuity;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Modules\Core\People\PersonRef;

/**
 * Resolves a personRef (user-{id} | employee-{id}) into the canonical document SUBJECT + User/Employee, tenant checked.
 * Invariant : an Employee keeps the subject `user:{id}` as soon as an account exists ; an Employee WITHOUT an account →
 * subject `employee:{id}` (no artificial account). Shared by every personRef document endpoint.
 */
final class PersonDocumentSubject
{
    /** @return array{0:DocumentSubject,1:?User,2:?Employee} */
    public static function resolve($company, string $personRef): array
    {
        $ref = PersonRef::parse($personRef);
        if ($ref === null) {
            abort(422, 'Invalid person reference.');
        }

        $user = null;
        $employee = null;

        if ($ref->isUser()) {
            $company->memberships()->where('user_id', $ref->id)->firstOrFail();
            $user = User::findOrFail($ref->id);
            $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('user_id', $user->id)->first();
        } else {
            $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($ref->id);
            $user = $employee->user_id ? User::find($employee->user_id) : null;
        }

        // ADR-770 : subject transition BEFORE any read/write addressed by personRef.
        PersonDocumentContinuity::settle($company, $user, $employee);

        $subject = $user !== null ? DocumentSubject::user($user->id) : DocumentSubject::employee($employee->id);

        return [$subject, $user, $employee];
    }
}
