<?php

use App\Http\Controllers\Hr\EquipmentController;
use App\Models\HrEmployee;
use App\Models\HrEquipment;
use App\Models\HrEquipmentIssuance;
use App\Models\User;
use App\Services\Hr\EquipmentAcknowledgement;
use App\Services\Hr\EquipmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Smalot\PdfParser\Parser;

$run = getenv('QA_RUN');
$isolated = getenv('QA_TARGET') === 'runner';
$origin = $isolated ? 'http://127.0.0.1:18419' : 'https://staging.epathways.co.nz';
$expectedRoot = $isolated ? getenv('GITHUB_WORKSPACE').'/candidate' : '/var/www/epathways-staging';
if (realpath(getcwd()) !== $expectedRoot || ! preg_match('/^\d+-\d+$/', $run ?: '')) {
    throw new RuntimeException('Expected staging path and run identifier.');
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (rtrim((string) config('app.url'), '/') !== $origin || ($isolated
        ? DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== getenv('RUNNER_TEMP').'/hr-equipment-synthetic.sqlite'
        : ! str_contains(strtolower(DB::connection()->getDatabaseName()), 'stag'))) {
    fwrite(STDERR, "Expected isolated staging configuration.\n");
    exit(1);
}
if (! class_exists(HrEquipmentIssuance::class) || ! Schema::hasTable('hr_equipment_issuance_files')) {
    fwrite(STDERR, "Waiting for staging deployment and issuance migration.\n");
    exit(1);
}
if (getenv('QA_MODE') === 'ready') {
    if (! str_contains(file_get_contents('app/Http/Controllers/Hr/EquipmentController.php'), "'hr_equipment_issuances.id', 'hr_equipment_issuances.hr_equipment_id'")) {
        fwrite(STDERR, "Waiting for the final equipment query revision.\n");
        exit(1);
    }
    $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create($origin.'/portal/hr/equipment'));
    echo 'Staging CLI route: '.$route->getName().'; HR enabled: '.(config('hr.enabled') ? 'yes' : 'no')."\n";
    exit;
}

config(['hr.notifications_enabled' => false]);
set_exception_handler(function (Throwable $error): void {
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
$tags = ["QA-TYPED-{$run}", "QA-DRAWN-{$run}"];
$email = "hr-uf1tuv-{$run}@example.test";
$adminEmail = "hr-uf1tuv-admin-{$run}@example.test";

switch (getenv('QA_MODE')) {
    case 'setup':
        $fixture = DB::transaction(function () use ($origin, $email, $adminEmail, $tags) {
            $password = Str::random(48);
            $adminPassword = Str::random(48);
            $user = User::create(['role' => 'sales', 'name' => 'Jamie Morgan QA', 'email' => $email, 'password' => $password, 'is_active' => true]);
            $admin = User::create(['role' => 'admin', 'name' => 'Equipment Admin QA', 'email' => $adminEmail, 'password' => $adminPassword, 'is_active' => true]);
            $employee = HrEmployee::create(['user_id' => $user->id, 'status' => 'active', 'employee_number' => $tags[0],
                'department' => 'Sales', 'position' => 'QA Employee']);
            $service = app(EquipmentService::class);
            $typed = $service->issue($admin, $employee, $tags[0], 'QA laptop', [
                'category' => 'Laptop', 'serial_number' => 'QA-L440', 'condition' => 'Good working condition',
                'details' => ['accessories' => 'USB-C charger and carry bag'],
            ]);
            $drawn = $service->issue($admin, $employee, $tags[1], 'QA headset', [
                'category' => 'Headset', 'serial_number' => 'QA-H770', 'condition' => 'New',
                'details' => ['accessories' => 'USB receiver'],
            ]);
            return [...compact('origin', 'email', 'adminEmail', 'password', 'adminPassword', 'tags'),
                'pdfId' => $typed->latestIssuance->id, 'drawnPdfId' => $drawn->latestIssuance->id];
        });
        echo json_encode($fixture, JSON_THROW_ON_ERROR);
        break;
    case 'exercise':
        $employee = HrEmployee::whereHas('user', fn ($query) => $query->where('email', $email))->sole();
        $admin = User::where('email', $adminEmail)->sole();
        $assets = HrEquipment::where('hr_employee_id', $employee->id)->whereIn('asset_tag', $tags)->get()->keyBy('asset_tag');
        $service = app(EquipmentAcknowledgement::class);
        $typedRecord = $assets[$tags[0]]->latestIssuance;
        $drawnRecord = $assets[$tags[1]]->latestIssuance;
        $typed = ['revision' => 1, 'method' => 'typed', 'name' => 'Jamie Taylor Morgan QA', 'consent' => true];
        try {
            $service->sign($admin, $typedRecord, $typed);
            throw new RuntimeException('An administrator was allowed to sign for the employee.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            if ($error->getStatusCode() !== 403) {
                throw $error;
            }
        }
        $service->sign($employee->user, $typedRecord, $typed);
        $signature = imagecreatetruecolor(360, 110);
        imagefill($signature, 0, 0, imagecolorallocate($signature, 255, 255, 255));
        $ink = imagecolorallocate($signature, 22, 40, 54);
        imageline($signature, 20, 20, 45, 85, $ink);
        imageline($signature, 45, 85, 135, 28, $ink);
        ob_start();
        imagepng($signature);
        $drawing = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        $service->sign($employee->user, $drawnRecord, ['revision' => 1, 'method' => 'drawn', 'drawing' => $drawing, 'consent' => true]);
        $request = Request::create($origin.'/portal/hr/equipment', 'GET');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $employee->user);
        $request->headers->set('X-Inertia', 'true');
        $controller = app(EquipmentController::class);
        $equipmentPage = $controller->index($request)->toResponse($request)->getContent();
        if (! str_contains($equipmentPage, $tags[0]) || ! str_contains($equipmentPage, $tags[1])) {
            throw new RuntimeException('The equipment page did not include both of the employee’s records.');
        }
        foreach ([$typedRecord->id => 'Typed full legal name', $drawnRecord->id => 'Drawn signature'] as $id => $method) {
            $response = $controller->pdf($request, HrEquipmentIssuance::findOrFail($id), $service);
            if ($response->headers->get('Content-Type') !== 'application/pdf' || ! str_contains((new Parser)->parseContent($response->getContent())->getText(), $method)) {
                throw new RuntimeException('Expected signed PDF output for '.$method);
            }
        }
        echo "Deployed staging application verified both signatures, PDF downloads, and administrator denial.\n";
        break;
    case 'verify':
        $employee = HrEmployee::whereHas('user', fn ($query) => $query->where('email', $email))->sole();
        $assets = HrEquipment::where('hr_employee_id', $employee->id)->whereIn('asset_tag', $tags)->get()->keyBy('asset_tag');
        foreach (array_combine($tags, ['typed', 'drawn']) as $tag => $method) {
            $record = $assets[$tag]->latestIssuance;
            if ($record->status !== 'signed' || $record->signature_method !== $method || $record->signed_by !== $employee->user_id
                || ! str_starts_with(base64_decode($record->signed_pdf), '%PDF')) {
                throw new RuntimeException("Expected a persisted {$method} acknowledgement.");
            }
        }
        echo "Both employee signatures and PDFs are persisted.\n";
        break;
    case 'cleanup':
        DB::transaction(function () use ($email, $adminEmail, $tags) {
            $user = User::withTrashed()->where('email', $email)->first();
            $admin = User::withTrashed()->where('email', $adminEmail)->first();
            if (! $user || ! $admin) {
                return;
            }
            $employee = HrEmployee::where('user_id', $user->id)->sole();
            $items = HrEquipment::where('hr_employee_id', $employee->id)->whereIn('asset_tag', $tags)->pluck('id');
            DB::table('hr_equipment_events')->whereIn('hr_equipment_id', $items)->delete();
            HrEquipmentIssuance::where('hr_employee_id', $employee->id)->whereIn('hr_equipment_id', $items)->delete();
            HrEquipment::where('hr_employee_id', $employee->id)->whereIn('id', $items)->delete();
            DB::table('hr_events')->where('actor_id', $admin->id)->where('subject_type', (new HrEquipment)->getMorphClass())->whereIn('subject_id', $items)->delete();
            DB::table('hr_audit_events')->whereIn('actor_id', [$user->id, $admin->id])->where('action', 'like', 'equipment.%')->delete();
            $employee->delete();
            $user->forceDelete();
            $admin->forceDelete();
        });
        break;
    default:
        throw new RuntimeException('Unknown fixture step.');
}
