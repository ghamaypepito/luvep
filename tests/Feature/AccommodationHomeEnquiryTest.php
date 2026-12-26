<?php

namespace Tests\Feature;

use App\Models\AccommodationHomeEnquiry;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccommodationHomeEnquiryTest extends TestCase
{
    use RefreshDatabase;

    private const FORM = '/accommodation/help-me-find-a-home';

    private const LEADS = '/portal/accommodation/leads';

    public function test_public_submission_without_listings_persists_as_a_private_cold_lead(): void
    {
        $this->assertFalse(Property::query()->exists());
        $this->get('/accommodation')->assertOk();
        $this->get(self::FORM)->assertInertia(fn ($page) => $page->component('accommodation/HomeEnquiry')
            ->where('budgets', [200, 300, 400, 500, 600, 700, 800, 900, 1000])->has('suburbs', 11));

        $data = $this->answers();
        $this->post(self::FORM, $data)->assertRedirect(self::FORM)->assertSessionHas('success');
        $this->post(self::FORM, $data)->assertRedirect(self::FORM);
        $this->assertDatabaseCount('accommodation_home_enquiries', 1);
        $this->assertDatabaseCount('accommodation_eoi_submissions', 0);

        $path = self::LEADS.'/home-enquiries/'.AccommodationHomeEnquiry::sole()->id;
        $this->get($path)->assertRedirect();
        $this->actingAs(User::factory()->create(['role' => 'education']))->get($path)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'accommodation']))->get(self::LEADS)
            ->assertInertia(fn ($page) => $page->component('portal/accommodation/ColdLeads')
                ->has('enquiries.data', 1)->has('registrations.data', 0));
        $this->get($path)->assertInertia(function ($page) use ($data) {
            $page->component('portal/accommodation/ColdLeadDetails')
                ->where('enquiry.source', 'Help Me Find a Home')->missing('enquiry.submission_token');
            foreach (\Illuminate\Support\Arr::except($data, ['submission_token']) as $key => $value) {
                $page->where('enquiry.'.$key, $value);
            }
        });

        $onboarding = '/portal/accommodation/onboarding';
        $this->get($onboarding.'?stage=registration&assigned_to=unassigned&search=jamie%40example.test')
            ->assertInertia(fn ($page) => $page->component('portal/accommodation/Applications')
                ->where('stageCounts.registration', 1)->where('stageCounts.all', 1)
                ->where('submissions.total', 1)->where('submissions.data.0.record_type', 'home_enquiry')
                ->where('submissions.data.0.property_label', null)->where('submissions.data.0.assigned_to', null)
                ->where('submissions.data.0.view_url', $path));
        $this->get($onboarding.'?stage=shortlisted')->assertInertia(fn ($page) => $page->where('submissions.total', 0)
            ->where('stageCounts.registration', 1));
        $this->get($onboarding.'?assigned_to=me')->assertInertia(fn ($page) => $page->where('submissions.total', 0)
            ->where('stageCounts.registration', 0));
        $this->get($onboarding.'?view=archived')->assertInertia(fn ($page) => $page->where('submissions.total', 0));
    }

    public function test_required_answers_and_the_conditional_suburb_are_validated(): void
    {
        $answers = $this->answers();
        $this->postJson(self::FORM, [])->assertUnprocessable()->assertJsonValidationErrors(
            array_values(array_diff(array_keys($answers), ['other_suburb']))
        );
        $this->postJson(self::FORM, [...$answers, 'other_suburb' => '', 'weekly_budget' => 650, 'household_size' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['other_suburb', 'weekly_budget', 'household_size']);
        $this->postJson(self::FORM, [...$answers, 'suburbs' => ['Unknown area'], 'phone' => 'abcdefgh'])
            ->assertUnprocessable()->assertJsonValidationErrors(['suburbs.0', 'phone']);
        $this->assertDatabaseCount('accommodation_home_enquiries', 0);
        $this->post(self::FORM, [...$answers, 'suburbs' => ['Albany']])->assertRedirect(self::FORM);
        $this->assertNull(AccommodationHomeEnquiry::sole()->other_suburb);
    }

    private function answers(): array
    {
        return [
            'submission_token' => (string) Str::uuid(), 'full_name' => 'Jamie Example',
            'email' => 'jamie@example.test', 'phone' => '+64 21 000 0000',
            'suburbs' => ['Hobsonville', 'Westgate', 'Other suburb or area'], 'other_suburb' => 'Te Atatū',
            'home_size' => '2–3 bedrooms', 'household_size' => 3, 'furnishing' => 'Fully furnished',
            'weekly_budget' => 700, 'move_in_date' => '2027-02-15',
            'stay_duration' => 'Long-term (12 months or more)', 'requirements' => 'None',
        ];
    }
}
