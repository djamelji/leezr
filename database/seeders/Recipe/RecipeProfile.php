<?php

namespace Database\Seeders\Recipe;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\System\SeedCredentials;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Data\CreateEmployeeData;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\CreateEmployeeUseCase;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Database\Seeders\RecipeReferenceSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * R0 — one profile of the recipe REFERENCE dataset (RecipeReferenceSeeder). Every profile asks the recipe guard itself
 * before writing anything : run alone (`db:seed --class=…`) it is refused on the shared DEV, on PROD and on any base that
 * is not a marked recipe clone, exactly like the reference seeder.
 *
 * Fictitious companies and people only ; every row is reached by a STABLE key (email, slug, code, name) so a second run
 * changes nothing. Accounts go through SeedCredentials (LEEZR_SEED_PASSWORD_FILE on an isolated base, else random) :
 * no password is ever written here.
 */
abstract class RecipeProfile extends Seeder
{
    final public function run(): void
    {
        RecipeReferenceSeeder::assertRecipeClone();
        $this->seed();
    }

    abstract protected function seed(): void;

    protected function user(string $email, string $first, string $last): User
    {
        return SeedCredentials::upsert(User::class, ['email' => $email],
            ['first_name' => $first, 'last_name' => $last, 'password' => SeedCredentials::NEW, 'password_set_at' => now()]);
    }

    protected function platformUser(string $email, string $first, string $last, PlatformRole $role): PlatformUser
    {
        $user = SeedCredentials::upsert(PlatformUser::class, ['email' => $email],
            ['first_name' => $first, 'last_name' => $last, 'password' => SeedCredentials::NEW]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    /** @param list<string> $permissions */
    protected function platformRole(string $key, string $name, array $permissions): PlatformRole
    {
        $role = PlatformRole::firstOrCreate(['key' => $key], ['name' => $name]);
        $role->permissions()->sync($this->ids(PlatformPermission::class, $permissions));

        return $role;
    }

    /** a company role with EXACTLY these permissions (structural rule of syncPermissionsSafe kept) @param list<string> $permissions */
    protected function companyRole(Company $company, string $key, string $name, bool $administrative, array $permissions): CompanyRole
    {
        $role = CompanyRole::updateOrCreate(['company_id' => $company->id, 'key' => $key],
            ['name' => $name, 'is_system' => false, 'is_administrative' => $administrative]);
        $role->syncPermissionsSafe($this->ids(CompanyPermission::class, $permissions));

        return $role;
    }

    protected function owner(Company $company, User $user): void
    {
        $company->memberships()->updateOrCreate(['user_id' => $user->id], ['role' => 'owner']);
    }

    protected function member(Company $company, User $user, CompanyRole $role): void
    {
        $company->memberships()->updateOrCreate(['user_id' => $user->id], ['role' => 'user', 'company_role_id' => $role->id]);
    }

    /** the person's HR record (one per person and company — CreateEmployeeUseCase), created once */
    protected function employee(Company $company, User $user, string $hireDate, ?int $managerId = null): Employee
    {
        $existing = Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('user_id', $user->id)->first();
        if ($existing) {
            if ($existing->manager_id !== $managerId) {
                $existing->update(['manager_id' => $managerId]);
            }

            return $existing;
        }

        return app(CreateEmployeeUseCase::class)->execute(new CreateEmployeeData(
            companyId: $company->id, firstName: (string) $user->first_name, lastName: (string) $user->last_name, hireDate: $hireDate,
            userId: $user->id, email: $user->email, managerId: $managerId,
        ));
    }

    /**
     * the current active contract, created and activated through the contract use cases, once ; $recordedAt dates the
     * recording (a contract recorded after its start date is what the leave take-over journey is about).
     */
    protected function activeContract(Employee $employee, string $type, float $weeklyHours, string $start, ?string $recordedAt = null, ?int $salaryCents = null): EmploymentContract
    {
        $contract = EmploymentContract::withoutGlobalScopes()->where('employee_id', $employee->id)->where('is_current', true)->first();
        if (! $contract) {
            $contract = app(CreateContractUseCase::class)->execute($employee, $type, 'horaire', $start, $weeklyHours, baseSalaryCents: $salaryCents);
            $contract = app(ActivateContractUseCase::class)->execute($contract);
            if ($recordedAt !== null) {
                DB::table('workforce_employment_contracts')->where('id', $contract->id)->update(['created_at' => $recordedAt]);
            }
        }

        return $contract->fresh();
    }

    /** @param class-string $model @param list<string> $keys @return list<int> */
    private function ids(string $model, array $keys): array
    {
        $ids = $model::whereIn('key', $keys)->pluck('id', 'key');
        $missing = array_diff($keys, $ids->keys()->all());
        if ($missing !== []) {
            throw new \RuntimeException(static::class.' : unknown permission(s) '.implode(', ', $missing));
        }

        return $ids->values()->all();
    }
}
