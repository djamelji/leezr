<?php

namespace App\Modules\Workforce\Employees\Services;

use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use Illuminate\Http\JsonResponse;

/**
 * ADR-962.65 — one person, one HR record per Company. Server-side, for every creation path (form, API, import,
 * record created from a member) and for an e-mail change :
 *
 * - an IN-POST record (any status but terminated) with the same e-mail or account → refused ; the client is offered
 *   that person's file ;
 * - a FORMER record (terminated) → refused ; the file offers the controlled rehire (ADR-940), history kept ;
 * - a MEMBER of this Company with that e-mail and no record → refused ; their file creates the record from the
 *   account (no second, unlinked person).
 *
 * The e-mail alone never merges anything : nothing is linked or rewritten here, the operator decides from the file.
 * Another Company's data is never read (the account check stays inside this Company's memberships).
 */
final class EmployeeDuplicateGuard extends \RuntimeException
{
    private function __construct(string $message, public readonly string $kind, public readonly string $personRef, public readonly string $name)
    {
        parent::__construct($message);
    }

    public static function assertNone(int $companyId, ?string $email, ?int $userId = null, ?int $ignoreEmployeeId = null, ?int $ownUserId = null): void
    {
        $email = $email !== null ? mb_strtolower(trim($email)) : '';
        if ($email === '' && ! $userId) {
            return;
        }

        $existing = Employee::withoutGlobalScopes()->where('company_id', $companyId)
            ->when($ignoreEmployeeId, fn ($q) => $q->where('id', '!=', $ignoreEmployeeId))
            ->where(function ($q) use ($email, $userId) {
                if ($email !== '') {
                    $q->orWhereRaw('LOWER(TRIM(email)) = ?', [$email]);
                }
                if ($userId) {
                    $q->orWhere('user_id', $userId);
                }
            })
            // an in-post record first, then the most recent former one
            ->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END', [Employee::STATUS_TERMINATED])->orderByDesc('id')
            ->first();

        if ($existing) {
            $former = $existing->status === Employee::STATUS_TERMINATED;
            throw new self(
                $former ? 'Cette personne est un ancien collaborateur de l\'entreprise : ouvrez sa fiche pour la réembaucher.'
                    : 'Un collaborateur avec cette adresse e-mail existe déjà : ouvrez sa fiche.',
                $former ? 'former' : 'active',
                "employee-{$existing->id}",
                trim("{$existing->first_name} {$existing->last_name}"),
            );
        }

        if ($email === '') {
            return;
        }

        $user = User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first(['id', 'first_name', 'last_name']);
        if ($user && (int) $user->id !== (int) $ownUserId && Membership::where('company_id', $companyId)->where('user_id', $user->id)->exists()) {
            throw new self(
                'Cette personne est déjà membre de l\'entreprise : créez son dossier depuis sa fiche.',
                'member',
                "user-{$user->id}",
                trim("{$user->first_name} {$user->last_name}"),
            );
        }
    }

    /** Laravel renders it as a field error the forms already show, plus what the client needs to offer the file. */
    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['email' => [$this->getMessage()]],
            'duplicate' => ['kind' => $this->kind, 'person_ref' => $this->personRef, 'name' => $this->name],
        ], 422);
    }
}
