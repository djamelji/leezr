<?php
// ADR-962.39 concurrency proof — used by tests/concurrency/last-super-admin-race.sh on a SCRATCH database only.
// Removes super_admin from user RACE_TARGET via the hotfix policy (locked) or without lock (RACE_MODE=unlocked), with a pause inside the window.
use App\Modules\Platform\Users\PlatformRoleAssignmentPolicy as P; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformUser;
$t = PlatformUser::find((int) getenv('RACE_TARGET')); $superId = PlatformRole::where('key','super_admin')->value('id');
$apply = function () use ($t, $superId) { usleep(1500000); $t->roles()->detach($superId); };
if (getenv('RACE_MODE') === 'unlocked') {
  $r = DB::transaction(function () use ($t, $superId, $apply) {
    $others = DB::table('platform_role_user')->where('platform_role_id',$superId)->where('platform_user_id','!=',$t->id)->count();
    if ($others < 1) return 409; $apply(); return 200; });
} else {
  $resp = P::whileKeepingOneSuperAdmin($t, true, $apply); $r = $resp ? $resp->getStatusCode() : 200;
}
echo "target={$t->id} status=$r";
