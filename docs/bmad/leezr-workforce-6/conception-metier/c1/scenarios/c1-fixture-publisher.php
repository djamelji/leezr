<?php
// C1 — RECIPE FIXTURE (marked clone only) : a second Platform operator able to PUBLISH a proposed version (four eyes).
// Governance set-up only : NO legal reviewer is designated and no review is simulated.
$perm = DB::table('platform_permissions')->whereIn('key', ['view_markets', 'publish_market_rules'])->pluck('id');
$role = DB::table('platform_roles')->where('key', 'c1_publisher')->value('id') ?? DB::table('platform_roles')->insertGetId(['key' => 'c1_publisher', 'name' => 'Recette C1 — publication (quatre yeux)', 'created_at' => now(), 'updated_at' => now()]);
foreach ($perm as $p) {
    DB::table('platform_role_permission')->updateOrInsert(['platform_role_id' => $role, 'platform_permission_id' => $p]);
}
$u = DB::table('platform_users')->where('email', 'gov-mgr@leezr.com')->value('id');
DB::table('platform_role_user')->updateOrInsert(['platform_user_id' => $u, 'platform_role_id' => $role]);
echo json_encode(['publisher' => 'gov-mgr@leezr.com', 'legal_reviewers' => \App\Modules\Platform\Markets\Rules\MarketRuleLegalReviewController::designatedCount()])."\n";
