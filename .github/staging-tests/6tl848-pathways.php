<?php

use App\Models\AccommodationMoveOut;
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

$run = getenv('QA_RUN');
$mode = getenv('QA_MODE');
$origin = 'https://staging.epathways.co.nz';
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$prefix = "qa-6tl848-{$run}";
$email = "{$prefix}@example.test";
$property = "Synthetic pathway QA {$run}";
$emails = array_map(fn ($label) => "{$prefix}-{$label}@example.test", ['renewal', 'move', 'history']);

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $property, $prefix, $emails) {
            foreach (User::where('email', $email)->where('role', 'accommodation')->get() as $user) {
                $user->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            $propertyId = Property::where('name', $property)->where('slug', $prefix)->value('id');
            if ($propertyId) {
                $ids = Tenant::where('property_id', $propertyId)->whereIn('email', $emails)->pluck('id');
                DB::table('accommodation_move_outs')->where('property_id', $propertyId)->whereIn('tenant_id', $ids)->delete();
                DB::table('accommodation_tenants')->where('property_id', $propertyId)->whereIn('id', $ids)->delete();
                DB::table('accommodation_properties')->where('id', $propertyId)->where('slug', $prefix)->delete();
            }
        });
        echo "Removed scoped synthetic staging records and disabled the temporary staff account.\n";
        exit(0);
    }

    if ($mode !== 'setup' || ! hash_equals((string) getenv('QA_SOURCE_HASH'),
        hash_file('sha256', 'app/Http/Controllers/Portal/Accommodation/MoveOutController.php'))) {
        throw new RuntimeException('The expected pipeline changes are not deployed.');
    }

    $password = Str::random(56);
    $fixtures = DB::transaction(function () use ($email, $password, $property, $prefix, $emails) {
        $place = Property::withoutEvents(fn () => Property::create(['name' => $property, 'slug' => $prefix, 'is_active' => true]));
        User::withoutEvents(fn () => User::create([
            'name' => 'Synthetic Pathway QA', 'email' => $email, 'password' => $password,
            'role' => 'accommodation', 'is_active' => true,
        ]));
        $tenants = [];
        $ends = now('Pacific/Auckland')->addMonth()->toDateString();
        foreach (['Renewal', 'Move', 'History'] as $index => $label) {
            $name = "Pipeline {$label} {$prefix}";
            $tenant = Tenant::withoutEvents(fn () => Tenant::create([
                'property_id' => $place->id, 'first_name' => $name, 'family_name' => 'Fixture',
                'email' => $emails[$index], 'contract_end' => $ends, 'contract_type' => 'fixed_term', 'current_status' => 'active',
            ]));
            $tenants[] = ['id' => $tenant->id, 'name' => $tenant->display_name];
        }
        $old = AccommodationMoveOut::create([
            'tenant_id' => $tenants[2]['id'], 'tenant_label' => $tenants[2]['name'],
            'property_id' => $place->id, 'property_label' => $property,
            'agreement_ends_on' => $ends, 'check_in_on' => now()->toDateString(), 'stage' => 'decision',
            'decision' => 'renewal', 'automatic_email' => false, 'closed_at' => now(),
        ]);
        $old->events()->create(['action' => 'check_in', 'actor' => 'Synthetic historical action', 'details' => []]);

        return ['tenants' => $tenants, 'historyId' => $old->id];
    });
    echo json_encode(compact('email', 'password', 'origin') + $fixtures, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, 'Staging fixture failed ('.$error::class.' at '.basename($error->getFile()).':'.$error->getLine().').'.PHP_EOL);
    exit(1);
}
