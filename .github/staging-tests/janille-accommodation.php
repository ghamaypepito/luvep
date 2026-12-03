<?php
use App\Models\Property;
use App\Models\PropertyHealthyHomesDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$origin = 'https://staging.epathways.co.nz';
$run = getenv('ACCOM_QA_RUN');
$mode = getenv('ACCOM_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || !preg_match('/^\d+-\d+$/D', $run ?: '')) exit(1);

$email = 'qa-accommodation-'.$run.'@example.test';
$code = 'QAJ'.$run;
$properties = fn () => Property::where('code', $code)->where('name', 'Staging Test Property');
try {
    if ($mode === 'cleanup') {
        $user = User::where('email', $email)->first();
        if ($user) {
            $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        foreach ($properties()->get() as $property) {
            foreach ($property->healthyHomesDocuments()->pluck('path') as $path) {
                if (!str_starts_with($path, "properties/{$property->id}/healthy-homes/")) exit(1);
                if (!Storage::disk(PropertyHealthyHomesDocument::DISK)->delete($path)) exit(1);
            }
            Property::withoutEvents(fn () => $property->delete());
        }
        echo "Synthetic properties, records and files removed. QA login disabled.\n";
        exit;
    }
    if ($mode === 'verify-schedule') {
        $user = User::where('email', $email)->sole();
        $entry = $properties()->sole();
        config(['accommodation.payment_schedule_editors' => [$email]]);
        $controller = app(App\Http\Controllers\Portal\Accommodation\PaymentScheduleController::class);
        $request = function (array $values) use ($user) {
            $request = Illuminate\Http\Request::create('/portal/accommodation/payment-schedule', 'POST', $values);
            $request->setUserResolver(fn () => $user);
            return $request;
        };
        $fields = [
            'property_manager_name' => 'Test Property Manager',
            'property_manager_phone' => '0215550100',
            'property_manager_email' => 'manager@example.test',
            'pm_payment_schedule' => 'Every Friday',
        ];
        $check = function (bool $condition) {
            if (!$condition) throw new RuntimeException('Unexpected staged schedule data');
        };
        $version = fn () => hash('sha256', json_encode($entry->refresh()->only(array_keys($fields)), JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($controller, $request, $entry, $fields, $version, $check) {
            $controller->store($request(['property_id' => $entry->id, ...$fields]));
            $check($entry->refresh()->pm_payment_schedule === 'Every Friday');
            $controller->update($request(['version' => $version(), 'pm_payment_schedule' => 'Every Tuesday']), $entry->id);
            $check($entry->refresh()->pm_payment_schedule === 'Every Tuesday');
            try {
                $controller->destroy($request(['version' => $version()]), $entry->id);
                throw new RuntimeException('Missing confirmation was unexpectedly accepted');
            } catch (Illuminate\Validation\ValidationException $error) {
                $check(isset($error->errors()['confirmed']));
            }
            $check($entry->refresh()->pm_payment_schedule === 'Every Tuesday');
            $controller->destroy($request(['version' => $version(), 'confirmed' => true]), $entry->id);
            $check($entry->refresh()->pm_payment_schedule === null && $entry->property_manager_name === null);
        });
        echo "PASS: authorized staging controller Add, Edit and confirmed Delete on a synthetic record; unconfirmed delete rejected and property retained.\n";
        exit;
    }
    if ($mode !== 'setup' || $properties()->exists() || User::withTrashed()->where('email', $email)->exists()) exit(1);
    if (config('accommodation.payment_schedule_editors') !== ['exaltinfo@luvep.co.nz', 'alane@ferdzservices.com', 'janilles@janilles.me']) exit(1);
    $migrations = DB::table('migrations')->whereIn('migration', [
        '2026_12_03_130000_create_property_detail_records',
        '2026_12_03_140000_correct_archibald_property_manager_email',
    ])->count();
    if ($migrations !== 2) exit(1);
    $contact = DB::table('accommodation_properties')->where('is_active', true)
        ->whereIn('code', ['#09', '09', '#9', '9'])
        ->whereRaw("LOWER(TRIM(COALESCE(NULLIF(address, ''), name))) LIKE ?", ['7/122 archibald road%kelston%'])
        ->pluck('property_manager_email');
    $correction = $contact->count() !== 1 ? 'staging target unavailable'
        : (strtolower(trim((string) $contact->sole())) === 'rentals3.newage@harcourts.co.nz' ? 'correct email verified' : 'different email on staging');
    if ($contact->contains('ls3.newage@harcourts.co.nz')) exit(1);
    $password = Str::random(48);
    $property = DB::transaction(function () use ($email, $password, $code) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Accommodation QA', 'email' => $email, 'password' => $password, 'role' => 'accommodation', 'is_active' => true,
        ]));
        return Property::withoutEvents(fn () => Property::create([
            'name' => 'Staging Test Property', 'address' => 'Staging Test Property', 'code' => $code,
            'is_active' => true, 'total_rooms' => 2, 'rent_single' => 200, 'status' => 'unavailable',
        ]));
    });
    echo json_encode(['origin' => $origin, 'loopback' => 'http://127.0.0.1:18643',
        'id' => $property->id, 'code' => $code, 'email' => $email, 'password' => $password,
        'correction' => $correction], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Accommodation staging fixture failed in '.$mode.' ('.$exception::class.").\n");
    exit(1);
}
