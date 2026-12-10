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
        Property::where('code', 'QAJ48531993473-1')->where('name', 'Staging Test Property')
            ->update(['is_active' => false]);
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
    if ($mode === 'serve') {
        $settings = config()->all();
        $settings['accommodation']['payment_schedule_editors'] = [$email];
        $settings['app']['url'] = 'http://127.0.0.1:18643';
        $settings['session']['domain'] = null;
        $settings['session']['secure'] = false;
        $settings['session']['cookie'] = 'accommodation_qa_session';
        $temp = sys_get_temp_dir().'/accommodation-qa-'.$run;
        if (!mkdir($temp, 0700)) exit(1);
        $cache = $temp.'/config.php';
        file_put_contents($cache, '<?php return '.var_export($settings, true).';');
        chmod($cache, 0600);
        $router = escapeshellarg(base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'));
        $command = 'cd public && APP_CONFIG_CACHE='.escapeshellarg($cache).' timeout 420s php -S 127.0.0.1:18643 '.$router;
        passthru($command, $exit);
        unlink($cache);
        rmdir($temp);
        exit($exit);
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
