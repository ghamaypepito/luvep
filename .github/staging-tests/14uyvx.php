<?php

use App\Models\{AccommodationMoveOut, EoiSubmission, Property, Tenant, User};
use App\Services\Reports\ReportWeek;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-staging') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$origin = 'https://staging.epathways.co.nz';
$run = getenv('REPORT_QA_RUN');
$mode = getenv('REPORT_QA_MODE');
if (rtrim(config('app.url'), '/') !== $origin || DB::connection()->getDatabaseName() !== 'epathways_staging'
    || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}

$email = "qa-14uyvx-staff-{$run}@example.test";
$propertyName = "QA 14UYVX {$run}";
$address = '14 Example Lane, Auckland (QA)';

try {
    if ($mode === 'cleanup') {
        DB::transaction(function () use ($email, $propertyName) {
            if ($staff = User::where('email', $email)->where('role', 'accommodation')->first()) {
                $staff->forceFill(['is_active' => false, 'remember_token' => null, 'password' => Str::random(56)])->saveQuietly();
                DB::table('sessions')->where('user_id', $staff->id)->delete();
            }
            if ($property = Property::where('name', $propertyName)->where('is_active', false)->first()) {
                $tenantIds = Tenant::withTrashed()->where('property_id', $property->id)->pluck('id');
                DB::table('accommodation_eoi_submissions')->where('property_id', $property->id)->whereIn('converted_to_tenant_id', $tenantIds)->delete();
                DB::table('accommodation_move_outs')->where('property_id', $property->id)->whereIn('tenant_id', $tenantIds)->delete();
                DB::table('accommodation_tenants')->where('property_id', $property->id)->whereIn('id', $tenantIds)->delete();
                $property->deleteQuietly();
            }
        });
        echo "Synthetic report records removed and temporary staff access disabled.\n";
        exit;
    }
    if ($mode !== 'setup' || User::withTrashed()->where('email', $email)->exists() || Property::where('name', $propertyName)->exists()
        || ! hash_equals(getenv('REPORT_QA_HASH') ?: '', hash_file('sha256', 'app/Services/Accommodation/WeeklyTenancyActivity.php'))) {
        throw new RuntimeException('Expected staging report build and unused fixture identity');
    }

    $password = Str::random(56);
    $periods = DB::transaction(function () use ($email, $password, $propertyName, $address, $run) {
        User::withoutEvents(fn () => User::create([
            'name' => 'Accommodation Staging QA', 'email' => $email, 'password' => $password,
            'role' => 'accommodation', 'is_active' => true,
        ]));
        $property = Property::createQuietly([
            'name' => $propertyName, 'address' => $address, 'rent_single' => 220,
            'status' => 'unavailable', 'is_active' => false,
        ]);

        $periods = [];
        foreach (['this_week' => 'This week', 'last_week' => 'Last week'] as $preset => $label) {
            $week = ReportWeek::forPreset($preset);
            $date = $preset === 'this_week' ? $week->start : $week->end->subSecond();
            $dateString = $date->toDateString();
            $periods[$preset] = ['label' => $label, 'date' => $dateString, 'rows' => []];
            foreach (['Move-Ins' => 'Move-In', 'Move-Outs' => 'Move-Out', 'Tenant Renewals' => 'Renewal'] as $card => $type) {
                $name = "$type QA ($label)";
                $addressEmail = 'qa-14uyvx-'.Str::slug("$type $preset $run").'@example.test';
                $tenant = Tenant::createQuietly([
                    'property_id' => $property->id, 'first_name' => $type, 'family_name' => "QA ($label)", 'email' => $addressEmail,
                    'contract_type' => 'fixed_term', 'current_status' => $type === 'Move-Out' ? 'vacated' : 'active',
                    'contract_start' => $dateString, 'contract_end' => $date->addYear()->toDateString(),
                ]);
                if ($type === 'Move-In') {
                    EoiSubmission::createQuietly([
                        'full_legal_name' => $name, 'preferred_name' => $type, 'id_number' => 'QA', 'email' => $addressEmail,
                        'mobile' => '000', 'visa_status' => 'Work Visa', 'nationality' => 'QA', 'age' => 30,
                        'room_type_interest' => 'single', 'tenancy_start_date' => $dateString, 'stay_duration' => '1 month',
                        'occupants' => '1', 'occupant_ages' => '30', 'employment_status' => 'Employed', 'current_address' => $address,
                        'current_address_duration' => '1 year', 'living_situation' => 'Renting', 'reason_for_moving' => 'QA',
                        'drinks_alcohol' => 'No', 'work_hours' => 'Day', 'flatmate_description' => 'QA', 'preferred_viewing_time' => 'Any',
                        'form_type' => 'hot', 'property_id' => $property->id, 'converted_to_tenant_id' => $tenant->id,
                        'status' => 'moved_in', 'move_in_date' => $dateString,
                    ]);
                } else {
                    $move = AccommodationMoveOut::create([
                        'tenant_id' => $tenant->id, 'tenant_label' => $name, 'property_id' => $property->id, 'property_label' => $address,
                        'agreement_ends_on' => $dateString, 'check_in_on' => $date->subMonth()->toDateString(), 'closed_at' => now(),
                        'stage' => $type === 'Move-Out' ? 'refunded' : 'decision', 'automatic_email' => false,
                        'decision' => $type === 'Move-Out' ? 'move_out' : 'renewal',
                        'move_out_on' => $type === 'Move-Out' ? $dateString : null,
                    ]);
                    if ($type === 'Renewal') {
                        $document = $tenant->documents()->make([
                            'category' => 'tenancy_agreement', 'name' => 'Synthetic renewal agreement.pdf',
                            'path' => "qa-14uyvx/$run/$preset.pdf", 'size' => 12,
                        ]);
                        $document->forceFill(['created_at' => $date->utc()])->save();
                        $move->events()->create([
                            'action' => 'complete_renewal', 'actor' => 'Staging QA',
                            'details' => ['tenant_document_id' => $document->id],
                        ]);
                    }
                }
                if ($type === 'Move-Out' && $preset === 'this_week') {
                    $tenant->deleteQuietly();
                }
                $periods[$preset]['rows'][$card] = ['name' => $name, 'id' => $tenant->id];
            }
        }
        return $periods;
    });
    echo json_encode(compact('origin', 'email', 'password', 'address', 'periods'), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, "Staging report fixture failed ($mode): ".$error::class."\n");
    exit(1);
}
