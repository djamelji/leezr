<?php
// ADR-962.39 concurrency proof — used by tests/concurrency/last-super-admin-race.sh on a SCRATCH database only.
use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformUser;
$super = PlatformRole::where('key','super_admin')->first();
DB::table('platform_role_user')->where('platform_role_id',$super->id)->delete();
$ids = [];
foreach (['race-a','race-b'] as $n) {
  $u = PlatformUser::updateOrCreate(['email'=>"$n@race.test"],['first_name'=>'Race','last_name'=>$n,'password'=>bin2hex(random_bytes(16))]);
  $u->roles()->sync([$super->id]); $ids[] = $u->id;
}
echo implode(',', $ids);
