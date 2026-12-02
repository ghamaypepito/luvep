<?php

use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('STAGE_FIXTURE_RUN');
$mode = getenv('STAGE_FIXTURE_MODE');
if (rtrim((string) config('app.url'), '/') !== $origin || ! preg_match('/^\d+-\d+$/', $run ?: '')) {
    fwrite(STDERR, "Staging fixture environment could not be verified.\n");
    exit(1);
}

$reference = "STAGING QA NZ4LUV {$run}";
$email = "qa-nz4luv-{$run}@example.test";
$tenantQuery = fn () => Tenant::where('first_name', 'Staging QA Tenant')->where('family_name', $reference);

try {
    if ($mode === 'setup') {
        $fixture = DB::transaction(function () use ($reference, $email, $tenantQuery, $origin) {
            if ($tenantQuery()->withTrashed()->exists() || User::withTrashed()->where('email', $email)->exists()) {
                throw new RuntimeException('The fixture already exists.');
            }
            $property = Property::createQuietly(['name' => $reference, 'rent_single' => 100, 'status' => 'unavailable']);
            $tenant = Tenant::createQuietly(['property_id' => $property->id, 'first_name' => 'Staging QA Tenant',
                'family_name' => $reference, 'contract_type' => 'fixed_term', 'current_status' => 'vacated']);
            $password = Str::random(48);
            User::createQuietly(['name' => 'Staging QA Accommodation', 'email' => $email,
                'password' => $password, 'role' => 'accommodation', 'is_active' => true]);

            return ['tenantId' => $tenant->id, 'origin' => $origin, 'email' => $email, 'password' => $password];
        });
        echo json_encode($fixture, JSON_THROW_ON_ERROR);
    } elseif ($mode === 'verify') {
        $tenant = $tenantQuery()->sole();
        $docs = $tenant->documents()->get();
        if ($docs->count() !== 4) {
            throw new RuntimeException('Expected four tenant documents.');
        }
        foreach (['visa', 'move_in_condition_report'] as $category) {
            $rows = $docs->where('category', $category);
            if ($rows->count() !== 2 || $rows->whereNull('media_file_id')->count() !== 1
                || $rows->whereNotNull('media_file_id')->count() !== 1) {
                throw new RuntimeException('Expected one direct and one Media Drive document for each category.');
            }
        }
        echo "Verified four distinct tenant records, one per category and upload path.\n";
    } elseif ($mode === 'cleanup') {
        User::where('email', $email)->first()?->forceFill([
            'is_active' => false, 'remember_token' => null, 'password' => Str::random(56),
        ])->saveQuietly();
        $tenant = $tenantQuery()->first();
        if ($tenant) {
            $root = \App\Models\MediaFolder::where('client_key', 'tenant:'.$tenant->id)->first();
            $documents = $tenant->documents()->get();
            $paths = $documents->whereNull('media_file_id')->pluck('path')->filter();
            foreach ($paths as $path) { \Illuminate\Support\Facades\Storage::disk('tenant_private')->delete($path); } 
            $paths = collect();
            $tenant->documents()->delete();
            if ($root) {
                $folderIds = $root->subtree()->pluck('id');
                $files = \App\Models\MediaFile::whereIn('folder_id', $folderIds);
                $paths = $paths->concat($files->pluck('file_path'));
                $files->delete();
                \App\Models\MediaFolder::whereIn('id', $folderIds)->orderByDesc('id')->delete();
            }
            foreach ($paths as $path) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
            }
            $tenant->deleteQuietly();
        }
        echo "Archived the synthetic tenant and disabled the temporary staff account.\n";
    } else {
        exit(1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Staging tenant fixture {$mode} failed (".get_class($error).").\n");
    exit(1);
}
