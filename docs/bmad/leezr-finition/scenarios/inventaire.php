<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$mods=[];
foreach (\App\Core\Modules\ModuleRegistry::definitions() as $k=>$m) {
  $c=$m->capabilities;
  $mods[$k]=['scope'=>$m->scope,'type'=>$m->type,'name'=>$m->name,'requires'=>$m->requires ?? ($m->dependencies ?? []),'nav'=>array_map(fn($i)=>($i['key']??'').'|'.($i['group']??'').'|'.($i['permission']??''),$c->navItems),'perms'=>count($m->permissions??[]),'priority'=>count($c->priorityProviders),'decisions'=>count($c->decisionProviders),'commercial'=>$m->commercialStatus ?? null];
}
$routes=['company'=>0,'platform'=>0,'other'=>0]; $byPrefix=[];
foreach (app('router')->getRoutes() as $r) {
  $u=$r->uri();
  $k=str_starts_with($u,'api/platform')?'platform':(str_starts_with($u,'api/')?'company':'other');
  $routes[$k]++;
  if ($k!=='other') { $seg=explode('/',$u)[$k==='platform'?2:1] ?? ''; $byPrefix[$k][$seg]=($byPrefix[$k][$seg]??0)+1; }
}
echo json_encode(['modules'=>$mods,'routes'=>$routes,'byPrefix'=>$byPrefix],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
