<?php
use App\Models\{ActivityLog, HrEmployee, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = (string) getenv('QA_RUN');
$mode = getenv('QA_MODE');
$files = ['resources/js/components/layout/AdminLayout.jsx','resources/js/components/layout/DashboardLayout.jsx'];
$revision = hash('sha256', implode('', array_map('file_get_contents',$files)));
if (!preg_match('/^\d+-\d+$/D',$run) || rtrim(config('app.url'),'/') !== $origin
    || DB::getDatabaseName() !== 'epathways_staging' || ($mode !== 'cleanup' && !hash_equals((string)getenv('QA_HASH'),$revision))) exit(2);

$emails = [];
foreach (['admin','super_admin','education'] as $role) {
    $emails[$role] = 'sidebar-qa-'.$role.'-'.$run.'@example.test';
}
try {
    if ($mode === 'setup') {
        $result = DB::transaction(function () use ($emails, $origin) {
            $accounts = [];
            foreach ($emails as $role=>$email) {
                $password = Str::random(48);
                $user = User::withoutEvents(fn () => User::create([
                    'name'=>'Sidebar Staging QA '.Str::headline($role), 'email'=>$email, 'password'=>$password, 'role'=>$role, 'is_active'=>true,
                ]));
                if ($user->isAdmin() && config('hr.enabled')) {
                    HrEmployee::create(['user_id'=>$user->id,'status'=>'active']);
                }
                $accounts[$role] = ['email'=>$email,'password'=>$password];
            }
            return ['origin'=>$origin,'accounts'=>$accounts,'hr'=>(bool) config('hr.enabled')];
        });
    } elseif ($mode === 'cleanup') {
        DB::transaction(function () use ($emails) {
            $users = User::whereIn('email', array_values($emails))->get();
            $ids = $users->modelKeys();
            DB::table('sessions')->whereIn('user_id',$ids)->delete();
            ActivityLog::whereIn('user_id',$ids)->delete();
            if (config('hr.enabled')) {
                HrEmployee::whereIn('user_id',$ids)->delete();
            }
            foreach ($users as $user) {
                $user->forceFill(['is_active'=>false,'remember_token'=>null,'password'=>Str::random(48)])->saveQuietly();
                $user->deleteQuietly();
            }
        });
        $result = ['cleaned'=>true];
    } else {
        exit(3);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR,'Sidebar fixture '.$mode.' failed at line '.$exception->getLine().': '.$exception::class."\n");
    exit(1);
}
