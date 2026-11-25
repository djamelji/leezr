<?php
// C1 — zone resolved by the engine for a shift created at the recipe place (location → its establishment → Market).
$loc = \App\Core\Workforce\WorkLocation::withoutGlobalScopes()->where('name', 'Quai territoire de recette')->firstOrFail();
echo json_encode(['location' => $loc->id, 'zone' => \App\Core\Workforce\ShiftTime::placeZone($loc->company_id, $loc->id), 'market_zone' => \App\Core\Workforce\ShiftTime::placeZone($loc->company_id, null)])."\n";
