<?php

namespace App\Modules\Workforce\Discipline\Extract;

use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * ADR-966.13 — shared by the discipline and incidents providers : the application's rule « never about oneself »
 * (ADR-962.78 rev. 3 C8, DisciplineAccess::isSelf) applied to the person who RECEIVES the archive. Every record about
 * that person is left out, with every relation of it (events, documents, sanctions…). The manifest states the rule in
 * EVERY archive, never a count nor an id : stating it only when such a record exists would reveal the procedure.
 */
final class DisciplineExtractSupport
{
    public const SELF_RULE = 'never about the recipient himself — the application\'s rule « never about oneself » (stated in every archive, whether or not such a record exists)';

    /** @return list<int> the employee records of the person receiving the archive, in this company */
    public static function selfEmployees(Company $company, ExtractSink $sink): array
    {
        return $sink->holderId === null ? [] : DB::table('workforce_employees')->where('company_id', $company->id)->where('user_id', $sink->holderId)
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return array{0: callable, 1: callable} employee number, user name */
    public static function resolvers(int $id): array
    {
        $employees = DB::table('workforce_employees')->where('company_id', $id)->pluck('employee_number', 'id');
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);

        return [fn ($v) => $employees[$v] ?? '', fn ($v) => $names[$v] ?? ''];
    }

    /** a stored piece, shipped once under $dir ; returns [archive file, state] */
    public static function shipper(FileInclusion $files, string $dir): \Closure
    {
        $shipped = [];

        return function (?string $path, ?string $sha, int $docId) use ($files, $dir, &$shipped): array {
            if (! $path) {
                return ['', ''];
            }
            if (! isset($shipped[$path])) {
                $target = "$dir/{$docId}_".basename($path);
                $state = $files->include($path, $sha, $target);
                $shipped[$path] = [$state === FileInclusion::INCLUDED ? $target : '', $state];
            }

            return $shipped[$path];
        };
    }
}
