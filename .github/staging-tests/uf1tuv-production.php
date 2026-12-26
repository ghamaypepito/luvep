<?php

use App\Models\HrEmployee;
use App\Models\HrEquipment;
use App\Models\HrEquipmentIssuance;
use App\Models\User;
use App\Services\Hr\EquipmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$run = getenv('QA_RUN');
$origin = 'https://luvep.com';
if (realpath(getcwd()) !== '/var/www/epathways-production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    fwrite(STDERR, "Invalid production fixture context.\n");
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $error): void {
    fwrite(STDERR, get_class($error).": production fixture operation failed.\n");
    exit(1);
});
if (rtrim((string) config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_production') {
    throw new RuntimeException('Expected the production application and database.');
}

config(['hr.notifications_enabled' => false]);
$email = "uf1tuv-live-{$run}@example.test";
$issuerEmail = "uf1tuv-live-issuer-{$run}@example.test";
$tags = ["QA-UF1TUV-TYPED-{$run}", "QA-UF1TUV-DRAWN-{$run}"];
$mode = getenv('QA_MODE');

if ($mode === 'setup') {
    $deployment = json_decode(file_get_contents('.deployment-source.json'), true, flags: JSON_THROW_ON_ERROR);
    if (($deployment['commit'] ?? null) !== '6db3ffbe6e5bef3464647d8dd15f6126e105ee0c'
        || ! config('hr.enabled') || ! config('hr.portal_mode')) {
        throw new RuntimeException('Expected the approved deployment with HR Space enabled.');
    }
    $fixture = DB::transaction(function () use ($origin, $email, $issuerEmail, $tags) {
        if (User::withTrashed()->whereIn('email', [$email, $issuerEmail])->exists()
            || HrEquipment::whereIn('asset_tag', $tags)->exists()) {
            throw new RuntimeException('Synthetic fixture identity is already in use.');
        }
        $password = Str::random(64);
        $employeeUser = User::withoutEvents(fn () => User::create(['role' => 'sales', 'name' => 'Jamie Morgan QA',
            'email' => $email, 'password' => $password, 'is_active' => true]));
        $issuer = User::withoutEvents(fn () => User::create(['role' => 'sales', 'name' => 'Equipment Issuer QA',
            'email' => $issuerEmail, 'password' => Str::random(64), 'is_active' => true, 'module_permissions' => ['hr.operations.manage']]));
        $employee = HrEmployee::create(['user_id' => $employeeUser->id, 'status' => 'active', 'employee_number' => $tags[0],
            'department' => 'Sales', 'position' => 'QA Employee']);
        $service = app(EquipmentService::class);
        $typed = $service->issue($issuer, $employee, $tags[0], 'QA laptop', ['category' => 'Laptop',
            'serial_number' => 'QA-L440', 'condition' => 'Good working condition', 'details' => ['accessories' => 'USB-C charger and carry bag']]);
        $drawn = $service->issue($issuer, $employee, $tags[1], 'QA headset', ['category' => 'Headset',
            'serial_number' => 'QA-H770', 'condition' => 'New', 'details' => ['accessories' => 'USB receiver']]);
        return [...compact('origin', 'email', 'password', 'tags'), 'pdfId' => $typed->latestIssuance->id, 'drawnPdfId' => $drawn->latestIssuance->id];
    });
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
    exit;
}

$worker = User::withTrashed()->where('email', $email)->where('name', 'Jamie Morgan QA')->first();
$issuer = User::withTrashed()->where('email', $issuerEmail)->where('name', 'Equipment Issuer QA')->first();
if ($mode === 'cleanup' && ! $worker && ! $issuer) {
    exit;
}
if (! $worker || ! $issuer) {
    throw new RuntimeException('Disposable accounts are missing.');
}
$employee = HrEmployee::where('user_id', $worker->id)->where('employee_number', $tags[0])->sole();
$assets = HrEquipment::where('hr_employee_id', $employee->id)->whereIn('asset_tag', $tags)->get()->keyBy('asset_tag');

if ($mode === 'verify') {
    foreach (array_combine($tags, ['typed', 'drawn']) as $tag => $method) {
        $record = $assets->get($tag)?->latestIssuance;
        if ($record?->status !== 'signed' || $record->signature_method !== $method || $record->signed_by !== $worker->id
            || $record->issued_by !== $issuer->id || ! str_starts_with(base64_decode($record->signed_pdf), '%PDF')) {
            throw new RuntimeException("Expected persisted {$method} acknowledgement and PDF.");
        }
    }
    echo "Verified both live records, their signing methods, signer identity and stored PDFs.\n";
    exit;
}
if ($mode !== 'cleanup') {
    throw new RuntimeException('Unexpected fixture mode.');
}
DB::transaction(function () use ($worker, $issuer) {
    foreach ([$worker, $issuer] as $user) {
        $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null, 'module_permissions' => []])->saveQuietly();
        DB::table('sessions')->where('user_id', $user->id)->delete();
    }
});
DB::transaction(function () use ($worker, $issuer, $employee, $assets) {
    $items = $assets->pluck('id');
    DB::table('hr_equipment_events')->where('hr_employee_id', $employee->id)->whereIn('hr_equipment_id', $items)->delete();
    HrEquipmentIssuance::where('hr_employee_id', $employee->id)->where('issued_by', $issuer->id)->whereIn('hr_equipment_id', $items)->delete();
    HrEquipment::where('hr_employee_id', $employee->id)->whereIn('id', $items)->delete();
    DB::table('hr_events')->where('actor_id', $issuer->id)->where('subject_type', (new HrEquipment)->getMorphClass())->whereIn('subject_id', $items)->delete();
    DB::table('hr_audit_events')->whereIn('actor_id', [$worker->id, $issuer->id])->where('action', 'like', 'equipment.%')->delete();
    $employee->delete();
    $worker->forceDeleteQuietly();
    $issuer->forceDeleteQuietly();
});
echo "Removed disposable production records and revoked both accounts.\n";
