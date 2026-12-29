<?php

namespace Tests\Feature;

use App\Mail\OnboardingStageEmail;
use App\Models\{AccommodationEmailMessage, EoiSubmission, User};
use App\Services\Accommodation\RecordCommunications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Tests\TestCase;

class AccommodationCommunicationsTest extends TestCase
{
    use RefreshDatabase;

    private function enquiry(string $name, string $email): EoiSubmission
    {
        return EoiSubmission::create([
            'full_legal_name' => $name, 'email' => $email, 'status' => 'new', 'form_type' => 'hot',
            'mobile' => '000', 'id_number' => 'synthetic', 'visa_status' => 'Work Visa', 'nationality' => 'Synthetic',
            'preferred_name' => $name, 'age' => 30, 'room_type_interest' => 'single',
            'tenancy_start_date' => '2027-01-01', 'stay_duration' => '1 month', 'occupants' => '1',
            'occupant_ages' => '30', 'employment_status' => 'Employed', 'current_address' => 'Synthetic',
            'current_address_duration' => '1 year', 'living_situation' => 'Renting', 'reason_for_moving' => 'Synthetic',
            'drinks_alcohol' => 'No', 'work_hours' => 'Day', 'flatmate_description' => 'Synthetic', 'preferred_viewing_time' => 'Any',
        ]);
    }

    public function test_reply_matches_original_thread_and_notifies_janille_only_once(): void
    {
        $this->withoutVite();
        $janille = User::factory()->create(['role' => 'accommodation', 'email' => 'janille-qa@example.test']);
        $other = User::factory()->create(['role' => 'accommodation']);
        config(['accommodation_onboarding.owners.Janille' => $janille->email]);
        $email = 'shared-household@example.test';
        $first = $this->enquiry('First Applicant', $email);
        $second = $this->enquiry('Second Applicant', $email);
        $mailer = (new MailManager(app()))->mailer('array');

        foreach ([$first, $second] as $enquiry) {
            (new OnboardingStageEmail('Accommodation enquiry', 'Test message', $enquiry->id))->to($email)->send($mailer);
        }
        $original = AccommodationEmailMessage::where('direction', 'out')->where('record_id', $second->id)->sole();
        $this->assertNotNull($original->occurred_at);
        $sent = $mailer->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertFalse($sent->getHeaders()->has(RecordCommunications::HEADER));
        $communications = app(RecordCommunications::class);
        $references = $communications->references('<'.$original->message_id.'>', '');
        $import = fn () => $communications->receive('<reply@example.test>', $email, $references, 'Re: Accommodation enquiry', 'Tuesday afternoon works.', now());
        $this->assertTrue($import());
        $this->assertFalse($import());

        $this->assertDatabaseHas('accommodation_email_messages', ['direction' => 'in', 'record_type' => 'enquiry', 'record_id' => $second->id]);
        $this->assertSame(1, $janille->notifications()->count());
        $this->assertSame(0, $other->notifications()->count());
        $this->assertSame('/portal/accommodation/communications/enquiry/'.$second->id, $janille->notifications()->sole()->data['link']);

        $this->actingAs($other)->get('/portal/accommodation/communications/enquiry/'.$second->id)
            ->assertOk()->assertInertia(fn ($page) => $page->has('messages.data', 2)
                ->where('record.name', 'Second Applicant')
                ->where('messages.data.0.body', 'Tuesday afternoon works.'));
        $this->get('/portal/accommodation/communications/enquiry/'.$first->id)->assertOk()
            ->assertInertia(fn ($page) => $page->has('messages.data', 1)->where('messages.data.0.direction', 'out'));
        $this->actingAs(User::factory()->create(['role' => 'education']))->get('/portal/accommodation/communications/enquiry/'.$second->id)->assertForbidden();
    }

    public function test_unmatched_accommodation_reply_requires_staff_review_and_verified_sender(): void
    {
        $this->withoutVite();
        $staff = User::factory()->create(['role' => 'accommodation', 'email' => 'janille-qa@example.test']);
        config(['accommodation_onboarding.owners.Janille' => $staff->email]);
        $same = $this->enquiry('Verified Applicant', 'correct@example.test');
        $wrong = $this->enquiry('Different Applicant', 'other@example.test');
        $communications = app(RecordCommunications::class);
        $this->assertFalse($communications->receive('unrelated@example.test', $same->email, ['unrelated@example.test'], 'Other email', 'Other portal', now()));
        $outbound = AccommodationEmailMessage::create(['direction' => 'out', 'message_id' => 'unassigned@accommodation.luvep.com',
            'address' => $same->email, 'occurred_at' => now()]);
        $this->assertTrue($communications->receive('review@example.test', $same->email, [$outbound->message_id], 'Needs review', 'Checking availability.', now()));
        $reply = AccommodationEmailMessage::where('direction', 'in')->sole();
        $this->assertNull($reply->record_id);
        $this->assertSame(0, $staff->notifications()->count());
        $url = '/portal/accommodation/communications/review/'.$reply->id;
        $this->actingAs($staff)->postJson($url, ['kind' => 'enquiry', 'record_id' => $wrong->id])->assertUnprocessable();
        $this->post($url, ['kind' => 'enquiry', 'record_id' => $same->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($same->id, $reply->fresh()->record_id);
        $this->assertSame($staff->id, $reply->fresh()->reviewed_by);
        $this->assertSame(1, $staff->notifications()->count());
    }
}
