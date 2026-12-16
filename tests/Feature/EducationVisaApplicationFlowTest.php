<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use App\Services\Education\VisaApplicationProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EducationVisaApplicationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_portal_uses_only_the_signed_in_clients_current_step(): void
    {
        $path = '/portal/lead/visa-application-process';
        $lead = Lead::create(['first_name' => 'Education', 'last_name' => 'Client', 'education_stage' => 'School Enrolment']);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Client', 'education_stage' => 'Started Course']);

        $this->get($path)->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['role' => 'lead', 'lead_id' => $lead->id]))
            ->get($path.'?lead_id='.$other->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('portal/lead/VisaApplicationProcess')
                ->where('currentStep', 4)
                ->missing('lead')
            );
    }

    public function test_progress_maps_recorded_stages_and_avoids_inventing_progress(): void
    {
        $progress = new VisaApplicationProgress();

        foreach ([
            ['New Lead', null, 1],
            ['Pre-Screening Done', 'For Assessment', 2],
            ['For Proposal', null, 3],
            ['Conditional Offer', null, 4],
            ['Endorsed to Immigration', 'Request for Medical', 5],
            ['Visa Lodged', 'Approved Visa', 6],
            ['Visa Lodged', 'Decline Visa', 6],
            ['Started Course', 'Approved Visa', 7],
            ['For Relodgement', 'Decline Visa', 5],
            ['School Enrolment', 'Withdrawn', null],
            ['On Hold', 'Approved Visa', null],
            [null, 'Approved Visa', null],
        ] as [$education, $immigration, $expected]) {
            $this->assertSame($expected, $progress->currentStep(new Lead([
                'education_stage' => $education,
                'immigration_stage' => $immigration,
            ])), "$education / $immigration");
        }
    }
}
