<?php
// ADR-963 — shared bootstrap of the storage concurrency recipe : recipe MySQL databases only, a private disk root under
// the system temp dir (never the application's storage).
chdir(dirname(__DIR__, 3));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
if (DB::connection()->getDriverName() !== 'mysql' || ! str_starts_with(DB::connection()->getDatabaseName(), 'leezr_recipe_')) { fwrite(STDERR, "recipe MySQL database only\n"); exit(1); }
config(['filesystems.disks.local.root' => sys_get_temp_dir().'/leezr-storage-recipe-'.DB::connection()->getDatabaseName(), 'documents.storage_canonical' => true]);
