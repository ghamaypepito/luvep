<?php

namespace Tests\Feature\Immigration;

use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeadFollowUpReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_lead_activities_are_internal_notes_and_count_in_the_authors_nz_report(): void
    {
        $this->withoutVite();
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-06T11:05:00Z')); // Monday in Auckland.
        $nova = User::factory()->create(['role' => User::ROLE_IMMIGRATION_MANAGER]);
        $coworker = User::factory()->create(['role' => User::ROLE_IMMIGRATION_MANAGER]);
        $lead = Lead::create(['first_name' => 'Follow-up', 'last_name' => 'Fixture', 'status' => 'New Leads']);
        $profile = "/portal/immigration/leads/{$lead->id}";
        $activity = ['date' => '2026-12-07', 'channel' => 'whatsapp', 'details' => 'Asked about available times.'];

        $this->actingAs($nova)->get($profile)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('immigrationFollowUp.days', [1, 4, 7])->where('immigrationFollowUp.today', '2026-12-07')->etc());
        foreach ([[1, 'contacted'], [4, 'follow_up'], [7, 'response']] as [$day, $kind]) {
            $this->from($profile)->post($profile.'/follow-up', ['day' => $day, 'activity' => $kind] + $activity)
                ->assertRedirect($profile)->assertSessionHasNoErrors();
        }
        $lead->notes()->create(['user_id' => $nova->id, 'body' => 'Ordinary note', 'kind' => 'general']);
        $this->post($profile.'/follow-up', ['day' => 7, 'activity' => 'follow_up', 'date' => '2026-12-06'] + $activity)
            ->assertSessionHasNoErrors();
        $this->actingAs($coworker)->post($profile.'/follow-up', ['day' => 4, 'activity' => 'follow_up'] + $activity)
            ->assertSessionHasNoErrors();

        $responseNote = "Immigration Day 7 · Response received · WhatsApp · 2026-12-07 (NZ date)\nAsked about available times.";
        $this->assertDatabaseHas('lead_notes', [
            'lead_id' => $lead->id, 'user_id' => $nova->id, 'author_name' => $nova->name,
            'kind' => 'client_contact', 'follow_up_day' => 7, 'follow_up_activity' => 'response',
            'body' => $responseNote,
        ]);
        $this->get($profile)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('notes', fn ($notes) => collect($notes)->contains(
                fn (array $note) => $note['body'] === $responseNote && $note['author_name'] === $nova->name
            ))->etc());

        $lead->update(['status' => 'Contact Attempted']);

        $this->actingAs($nova)->get('/portal/immigration/reports?preset=this_week')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('leadFollowUps.leadsContacted', 1)
                ->where('leadFollowUps.followUpsMade', 1)
                ->where('leadFollowUps.responsesReceived', 1)
                ->has('leadFollowUps.entries', 3)
                ->where('leadFollowUps.entries.0.status', 'Contact Attempted')
                ->where('leadFollowUps.entries.0.leadName', 'Follow-up Fixture')->etc());
        $this->get('/portal/immigration/reports?preset=last_week')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('leadFollowUps.entries', 1)->where('leadFollowUps.entries.0.date', '2026-12-06')->etc());

        $lead->update(['is_immigration_case' => true]);
        $this->get('/portal/immigration/reports?preset=this_week')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('leadFollowUps.entries', 3)
                ->where('leadFollowUps.entries.0.leadId', null)
                ->where('leadFollowUps.entries.0.status', 'Outside lead pipeline')->etc());
        Mail::assertNothingOutgoing();
    }

    public function test_follow_up_route_rejects_invalid_entries_other_portals_and_non_pipeline_leads(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06T11:05:00Z'));
        $manager = User::factory()->create(['role' => User::ROLE_IMMIGRATION_MANAGER]);
        $educator = User::factory()->create(['role' => 'education']);
        $lead = Lead::create(['first_name' => 'Intake', 'last_name' => 'Fixture', 'status' => 'New Leads']);
        $case = Lead::create(['first_name' => 'Existing', 'last_name' => 'Case', 'is_immigration_case' => true]);
        $route = "/portal/immigration/leads/{$lead->id}/follow-up";
        $valid = ['day' => 1, 'activity' => 'contacted', 'date' => '2026-12-07', 'channel' => 'email'];

        $this->actingAs($educator)->post($route, $valid)->assertForbidden();
        $this->actingAs($manager)->post("/portal/immigration/leads/{$case->id}/follow-up", $valid)->assertNotFound();
        $this->post($route, ['day' => 2, 'activity' => 'invalid', 'date' => '2026-12-08', 'channel' => 'invalid'])
            ->assertSessionHasErrors(['day', 'activity', 'date', 'channel']);
        $this->assertSame(0, LeadNote::count());
    }

    public function test_staff_can_classify_their_existing_notes_using_the_original_activity_date(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-14T11:05:00Z')); // 15 December in Auckland.
        $manager = User::factory()->create(['role' => User::ROLE_IMMIGRATION_MANAGER]);
        $coworker = User::factory()->create(['role' => User::ROLE_IMMIGRATION_MANAGER]);
        $lead = Lead::create(['first_name' => 'Reported', 'last_name' => 'Fixture', 'status' => 'Contacted']);
        $other = Lead::create(['first_name' => 'Different', 'last_name' => 'Fixture']);
        $profile = "/portal/immigration/leads/{$lead->id}";
        $report = '/portal/immigration/reports?preset=custom&from=2026-12-14&to=2026-12-14';
        $this->actingAs($manager)->from($profile)->post($profile.'/notes', ['body' => 'Followed up by phone and sent the requested details.'])
            ->assertRedirect($profile)->assertSessionHasNoErrors();
        $note = $lead->notes()->sole();
        $url = $profile."/notes/{$note->id}/follow-up";
        $base = ['date' => '2026-12-14', 'channel' => 'phone', 'day' => '4'];

        $this->get($report)->assertOk()->assertInertia(fn (Assert $page) => $page->has('leadFollowUps.entries', 0)->etc());
        $this->actingAs($coworker)->patch($url, $base + ['activity' => 'response'])->assertForbidden();
        $this->actingAs($manager)->patch("/portal/immigration/leads/{$other->id}/notes/{$note->id}/follow-up", $base + ['activity' => 'response'])->assertNotFound();
        $this->patch($url, ['date' => '2026-12-16'] + $base + ['activity' => 'follow_up'])->assertSessionHasErrors('date');

        $this->from($profile)->patch($url, $base + ['activity' => 'follow_up'])->assertRedirect($profile)->assertSessionHasNoErrors();
        $this->patch($url, $base + ['activity' => 'follow_up'])->assertSessionHasNoErrors();
        $this->patch($url, $base + ['activity' => 'response'])->assertSessionHasErrors('activity');
        $this->assertSame(1, $lead->notes()->count());
        $this->assertSame($note->body, $note->fresh()->body);

        $this->from($profile)->get($report)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('leadFollowUps.leadsContacted', 1)->where('leadFollowUps.followUpsMade', 1)
            ->where('leadFollowUps.responsesReceived', 0)->has('leadFollowUps.entries', 1)
            ->where('leadFollowUps.entries.0.id', $note->id)->where('leadFollowUps.entries.0.date', '2026-12-14')->etc());
        $this->get('/portal/immigration/reports?preset=today')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('leadFollowUps.entries', 0)->etc());
    }
}
