<?php
if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::getDatabaseName() !== 'epathways_staging') exit(2);
$file = 'app/Http/Controllers/Admin/SocialWorkspaceTestController.php';
if (!hash_equals(getenv('BEFORE_HASH'), hash_file('sha256',$file))) exit(3);
$path = Illuminate\Support\Facades\Storage::disk('local')->path('social-workspace-test/v1/index.html');
if (is_file($path)) { echo "Social release present at check time\n"; exit(4); }
try {
  $app->make(App\Http\Controllers\Admin\SocialWorkspaceTestController::class)->index(
    Illuminate\Http\Request::create('https://staging.epathways.co.nz/social/compose'),
    $app->make(App\Services\Ghl\GhlConnection::class)
  );
  exit(5);
} catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
  if ($e->getStatusCode() !== 503 || $e->getMessage() !== 'The Social test release is unavailable.') exit(6);
  echo json_encode(['pre_reorder_controller_hash_matches'=>true,'staging_release_file_missing'=>true,'baseline_controller_status'=>503,'reason'=>$e->getMessage()])."\n";
}
