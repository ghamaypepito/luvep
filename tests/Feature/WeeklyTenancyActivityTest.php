<?php

namespace Tests\Feature;

use App\Models\AccommodationMoveOut;
use App\Models\EoiSubmission;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class WeeklyTenancyActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_use_completed_activity_and_auckland_week_boundaries(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-07T02:00:00Z'));
        $this->actingAs(User::factory()->create(['role' => 'accommodation']));

        $property = Property::create(['name' => 'Test property', 'address' => '29 Vazey Way', 'rent_single' => 220, 'status' => 'available']);
        $tenant = Tenant::create([
            'property_id' => $property->id, 'first_name' => 'Jamie', 'family_name' => 'Example',
            'contract_type' => 'fixed_term', 'current_status' => 'vacated',
        ]);

        foreach (['moved_in' => '2026-12-06', 'payment_confirmed' => '2026-12-07'] as $status => $date) {
            EoiSubmission::create([
                'full_legal_name' => 'Jamie Example', 'preferred_name' => 'Jamie', 'id_number' => 'test',
                'email' => "$status@example.test", 'mobile' => '000', 'visa_status' => 'Work Visa',
                'nationality' => 'Test', 'age' => 30, 'room_type_interest' => 'single',
                'tenancy_start_date' => $date, 'stay_duration' => '1 month', 'occupants' => '1',
                'occupant_ages' => '30', 'employment_status' => 'Employed', 'current_address' => 'Test address',
                'current_address_duration' => '1 year', 'living_situation' => 'Renting', 'reason_for_moving' => 'Test',
                'drinks_alcohol' => 'No', 'work_hours' => 'Day', 'flatmate_description' => 'Test',
                'preferred_viewing_time' => 'Any', 'form_type' => 'hot',
                'property_id' => $property->id, 'converted_to_tenant_id' => $tenant->id,
                'status' => $status, 'move_in_date' => $date,
            ]);
        }

        $makeRecord = fn (array $values) => AccommodationMoveOut::create($values + [
            'tenant_id' => $tenant->id, 'tenant_label' => $tenant->display_name,
            'property_id' => $property->id, 'property_label' => $property->name,
            'check_in_on' => '2026-11-01', 'stage' => 'decision', 'closed_at' => now(),
        ]);

        $makeRecord(['agreement_ends_on' => '2026-12-07', 'decision' => 'move_out', 'move_out_on' => '2026-12-07']);
        $makeRecord(['agreement_ends_on' => '2027-01-01', 'decision' => 'move_out', 'move_out_on' => '2026-12-07', 'closed_at' => null]);
        $legacy = $makeRecord(['agreement_ends_on' => '2026-12-01', 'decision' => 'renewal']);
        $legacy->events()->create(['action' => 'complete_renewal', 'actor' => 'Staff', 'details' => []]);

        foreach (['2026-12-06 10:59:59', '2026-12-06 11:00:00'] as $index => $savedAt) {
            $renewal = $makeRecord(['agreement_ends_on' => '2026-10-0'.($index + 1), 'decision' => 'renewal']);
            $document = $tenant->documents()->create([
                'category' => 'tenancy_agreement', 'name' => 'Signed renewal.pdf', 'path' => "test/$index.pdf", 'size' => 12,
            ]);
            $document->forceFill(['created_at' => $savedAt])->save();
            $renewal->events()->create(['action' => 'complete_renewal', 'actor' => 'Staff', 'details' => ['tenant_document_id' => $document->id]]);
        }
        $tenant->delete();

        $current = $this->get('/portal/accommodation/reports?preset=this_week')->assertOk()->inertiaProps()['tenancyActivity'];
        $previous = $this->get('/portal/accommodation/reports?preset=last_week')->assertOk()->inertiaProps()['tenancyActivity'];

        $this->assertSame([], $current['move_ins']);
        $this->assertSame([], $previous['move_outs']);
        $this->assertSame(['2026-12-06'], array_column($previous['move_ins'], 'date'));
        $this->assertSame(['2026-12-07'], array_column($current['move_outs'], 'date'));
        $this->assertSame(['2026-12-07'], array_column($current['renewals'], 'date'));
        $this->assertSame(['2026-12-06'], array_column($previous['renewals'], 'date'));
        $this->assertSame('Jamie Example', $current['renewals'][0]['tenant']);
        $this->assertSame('29 Vazey Way', $current['renewals'][0]['property']);
        $this->assertSame('Completed', $current['renewals'][0]['status']);
        $this->get($current['renewals'][0]['tenant_url'])->assertOk();
        $this->get($current['renewals'][0]['tenant_url'].'/edit')->assertNotFound();
    }
}
