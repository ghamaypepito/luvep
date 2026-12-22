<?php

use App\Models\AccommodationHomeEnquiry;
use App\Models\AccommodationMoveOut;
use App\Models\EoiSubmission;
use App\Models\PreTenancyForm;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Accommodation\MoveOutWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

if (realpath(getcwd()) !== '/var/www/epathways-production') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = getenv('QA_RUN');
if (DB::connection()->getDatabaseName() !== 'epathways_production' || ! preg_match('/^\d+-\d+$/D', $run ?: '')) {
    exit(1);
}
$staffEmail = "qa-dd18qn-prod-staff-{$run}@example.test";
$tenantEmail = "qa-dd18qn-prod-tenant-{$run}@example.test";
$coldEmail = "qa-dd18qn-prod-cold-{$run}@example.test";
$name = "QA DD18QN Live {$run}";
$propertyName = "$name House";
$action = getenv('QA_ACTION');
if ($action === 'cleanup') {
    $staff = User::where('email', $staffEmail)->first();
    if ($staff) {
        $staff->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
        DB::table('accommodation_duplicate_reviews')->where('reviewed_by', $staff->id)->delete();
        DB::table('sessions')->where('user_id', $staff->id)->delete();
    }
    DB::table('accommodation_renewal_requests')->where('email', $tenantEmail)->delete();
    if ($tenant = Tenant::where('email', $tenantEmail)->first()) {
        foreach (AccommodationMoveOut::where('tenant_id', $tenant->id)->get() as $term) {
            $formId = $term->renewal_form_id;
            $term->forceFill(['renewal_form_id' => null])->saveQuietly();
            $term->events()->delete();
            if ($formId) {
                $form = PreTenancyForm::find($formId);
                foreach ($form?->data['documents'] ?? [] as $document) {
                    if (! empty($document['path']) && str_starts_with($document['path'], "pre-tenancy-general/{$formId}/")) {
                        Illuminate\Support\Facades\Storage::disk('local')->delete($document['path']);
                    }
                }
                $form?->delete();
            }
            $term->delete();
        }
        $tenant->forceDeleteQuietly();
    }
    EoiSubmission::where('email', $tenantEmail)->forceDelete();
    AccommodationHomeEnquiry::where('email', $coldEmail)->delete();
    Property::where('name', $propertyName)->delete();
    if ($staff) {
        $staff->deleteQuietly();
    }
    echo '{}';
    exit;
}

if ($action === 'verify') {
    $tenant = Tenant::where('email', $tenantEmail)->sole();
    $record = AccommodationMoveOut::where('tenant_id', $tenant->id)->sole();
    $form = PreTenancyForm::findOrFail($record->renewal_form_id);
    if ($form->renewal_move_out_id !== $record->id || EoiSubmission::where('email', $tenantEmail)->count() !== 1) {
        exit(1);
    }
    echo '{}';
    exit;
}

if ($action === 'link') {
    $tenant = Tenant::where('email', $tenantEmail)->sole();
    $record = AccommodationMoveOut::where('tenant_id', $tenant->id)->sole();
    config(['mail.default' => 'array']);
    $files = [];
    DB::transaction(fn () => app(MoveOutWorkflow::class)->apply($record, 'renew', ['notes' => 'Synthetic request verified by QA.'], 'Accommodation QA', $files));
    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    if (! preg_match('~/apply/tenancy-renewal/[A-Za-z0-9]{64}~', $message->getTextBody(), $match)) {
        exit(1);
    }
    echo json_encode(['path' => $match[0]], JSON_THROW_ON_ERROR);
    exit;
}

if ($action !== 'setup') {
    exit(1);
}
$password = Str::random(48);
$ids = DB::transaction(function () use ($name, $staffEmail, $password, $propertyName, $tenantEmail, $coldEmail) {
    User::withoutEvents(fn () => User::create(['name' => 'Accommodation QA', 'role' => 'accommodation', 'email' => $staffEmail,
        'password' => $password, 'is_active' => true]));
    $property = Property::create(['name' => $propertyName, 'address' => $propertyName, 'rent_single' => 220, 'status' => 'available', 'is_active' => false]);
    $tenant = Tenant::create([
        'property_id' => $property->id, 'first_name' => $name, 'family_name' => 'Tenant', 'email' => $tenantEmail,
        'phone' => '0210001234', 'contract_start' => now()->subYear(), 'contract_end' => now()->addWeeks(8),
        'contract_type' => 'fixed_term', 'current_status' => 'active',
    ]);
    $term = AccommodationMoveOut::create([
        'tenant_id' => $tenant->id, 'tenant_label' => $tenant->display_name, 'property_id' => $property->id,
        'property_label' => $propertyName, 'agreement_ends_on' => $tenant->contract_end->toDateString(),
        'check_in_on' => $tenant->contract_end->subMonthNoOverflow()->toDateString(), 'stage' => 'check_in', 'automatic_email' => false,
    ]);
    $hot = EoiSubmission::create([
        'full_legal_name' => "$name Hot", 'id_number' => 'QA-ID', 'visa_status' => 'Work Visa',
        'nationality' => 'Filipino', 'preferred_name' => $name, 'email' => $tenantEmail,
        'mobile' => '+64 21 000 1234', 'age' => 28, 'form_type' => 'hot',
        'room_type_interest' => 'One Ensuite Room (private toilet and bathroom)', 'property_id' => $property->id,
        'property_interested' => $propertyName, 'tenancy_start_date' => now()->addMonth(), 'stay_duration' => '12 months',
        'occupants' => 'Just me', 'occupant_ages' => '28', 'employment_status' => 'Full-time employment',
        'current_address' => $propertyName, 'current_address_duration' => '2 years', 'living_situation' => 'Renting',
        'reason_for_moving' => 'QA', 'drinks_alcohol' => 'Socially', 'work_hours' => 'Day',
        'flatmate_description' => 'Tidy', 'preferred_viewing_time' => 'Flexible',
    ]);
    AccommodationHomeEnquiry::create([
        'submission_token' => (string) Str::uuid(), 'full_name' => "$name Cold", 'email' => $coldEmail,
        'phone' => '0210009999', 'suburbs' => ['Albany'], 'home_size' => 'Two bedrooms', 'household_size' => 2,
        'furnishing' => 'Either is fine', 'weekly_budget' => 600, 'move_in_date' => now()->addMonth(),
        'stay_duration' => 'Long-term (12 months or more)', 'requirements' => 'None', 'source' => AccommodationHomeEnquiry::SOURCE,
    ]);

    return ['hot' => $hot->id, 'term' => $term->id, 'tenant' => $tenant->id];
});
echo json_encode($ids + compact('password', 'staffEmail', 'tenantEmail', 'name', 'propertyName'), JSON_THROW_ON_ERROR);
