<?php

namespace Tests\Feature\Education;

use App\Models\ActivityLog;
use App\Models\EducationReportActivity;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class EducationPersonalReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-12T00:00:00Z'));
        Mail::fake();
        Notification::fake();
        Bus::fake();
        Http::preventStrayRequests();
    }

    private function staff(array $extra = []): User
    {
        return User::factory()->create(array_merge(['role' => 'education'], $extra));
    }

    private function client(array $extra = []): Lead
    {
        return Lead::create(array_merge(['first_name' => 'Synthetic', 'last_name' => 'Student',
            'is_student' => true, 'education_stage' => 'School Enrolment', 'stage_history' => []], $extra));
    }

    private function payload(Lead $lead, array $extra = []): array
    {
        return array_merge(['lead_id' => $lead->id, 'kind' => 'enrolment', 'occurred_on' => '2026-11-10',
            'details' => 'Synthetic university, programme A', 'submission_key' => (string) Str::uuid()], $extra);
    }

    private function report(User $user, string $query = '?preset=this_week'): array
    {
        $response = $this->actingAs($user)->get('/portal/education/reports'.$query)->assertOk();
        $props = json_decode(json_encode($response->viewData('page')), true)['props'];
        $this->assertNull($props['error'] ?? null);
        $this->assertArrayHasKey('personalReport', $props);
        return $props;
    }

    private function statusLog(User $actor, Lead $lead, string $new, string $at = '2026-11-11 23:00:00'): void
    {
        $log = ActivityLog::create(['user_id' => $actor->id, 'action' => 'lead.updated',
            'properties' => ['subject_type' => 'Lead', 'subject_id' => $lead->id,
                'changes' => ['status' => ['old' => 'New Leads', 'new' => $new]]]]);
        $log->forceFill(['created_at' => $at])->saveQuietly();
    }

    public function test_ten_enrolments_for_one_student_are_ten_dated_activities_without_stage_changes(): void
    {
        $emma = $this->staff();
        $student = $this->client();
        $before = $student->fresh()->getAttributes();
        Mail::fake(); Notification::fake(); Bus::fake();
        for ($i = 1; $i <= 10; $i++) {
            $this->actingAs($emma)->post('/portal/education/reports/activities',
                $this->payload($student, ['details' => 'Synthetic school '.$i]))->assertRedirect()->assertSessionHasNoErrors();
        }
        $p = $this->report($emma)['personalReport'];
        $this->assertSame(10, $p['counts']['enrolment']['events']);
        $this->assertSame(1, $p['counts']['enrolment']['clients']);
        $this->assertCount(10, $p['entries']['data']);
        foreach ($p['entries']['data'] as $row) {
            $this->assertSame('Synthetic Student', $row['client']);
            $this->assertSame('2026-11-10', $row['date']);
        }
        $this->assertSame($before, $student->fresh()->getAttributes());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_contact_attribution_is_actor_specific_and_excludes_students_and_unknown_actors(): void
    {
        $emma = $this->staff();
        $nova = $this->staff(['role' => 'immigration_manager', 'portal_access' => ['education']]);
        $own = $this->client(['is_student' => false, 'education_stage' => null, 'status' => 'Contact Attempted']);
        $other = $this->client(['is_student' => false, 'education_stage' => null, 'status' => 'Contact Attempted']);
        $student = $this->client();
        $this->statusLog($emma, $own, 'Contact Attempted');
        $this->statusLog($emma, $own, 'Contact Attempted', '2026-11-11 22:00:00');
        $this->statusLog($nova, $other, 'Contact Attempted');
        $this->statusLog($emma, $student, 'Contact Attempted');
        $this->statusLog($emma, $own, 'Contacted for Booking');
        $this->statusLog($emma, $own, 'Contact Attempted', '2026-11-08 10:59:59');
        $this->statusLog($emma, $own, 'Contact Attempted', '2026-11-08 10:00:00');
        $this->statusLog($nova, $other, 'Contacted', '2026-11-08 10:00:00');
        ActivityLog::create(['action' => 'lead.updated', 'properties' => ['subject_type' => 'Lead',
            'subject_id' => $other->id, 'changes' => ['status' => ['old' => 'New Leads', 'new' => 'Contact Attempted']]]]);
        $personal = $this->report($emma)['personalReport'];
        $contacts = $personal['contacts'];
        $this->assertSame(['Contact Attempted' => 1, 'Contacted' => 0], $personal['contact_accumulated']);
        $this->assertSame([$own->id], array_column($contacts['Contact Attempted'], 'id'));
        $this->assertSame([$own->id], array_column($contacts['Contacted'], 'id'));
        $this->assertSame([$other->id], array_column($this->report($nova)['personalReport']['contacts']['Contact Attempted'], 'id'));
    }

    public function test_weekly_notes_are_personal_and_do_not_overwrite_shared_or_other_portal_notes(): void
    {
        $emma = $this->staff();
        $other = $this->staff();
        Setting::set('weekly_report_note:education:2026-11-09', 'Shared Education note');
        Setting::set('weekly_report_note:immigration:2026-11-09', 'Immigration note');
        $notes = ['week_start' => '2026-11-09', 'accomplishments' => 'Called five clients',
            'other_activities' => 'Team meeting', 'next_week_tasks' => 'Review offers'];
        $this->actingAs($emma)->post('/portal/education/reports/personal-notes', $notes)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Called five clients', $this->report($emma)['personalReport']['notes']['accomplishments']);
        $this->assertSame('', $this->report($other)['personalReport']['notes']['accomplishments']);
        $this->assertSame('', $this->report($emma, '?preset=last_week')['personalReport']['notes']['accomplishments']);
        $this->assertSame('Shared Education note', Setting::get('weekly_report_note:education:2026-11-09'));
        $this->assertSame('Immigration note', Setting::get('weekly_report_note:immigration:2026-11-09'));
        $this->actingAs($emma)->postJson('/portal/education/reports/personal-notes',
            array_merge($notes, ['week_start' => '2026-11-10']))->assertUnprocessable();
        $this->postJson('/portal/education/reports/personal-notes',
            array_merge($notes, ['week_start' => '2026-11-16']))->assertUnprocessable();
    }

    public function test_retry_keys_prevent_duplicates_and_actor_cannot_be_spoofed(): void
    {
        $emma = $this->staff();
        $other = $this->staff();
        $payload = $this->payload($this->client(), ['user_id' => $other->id]);
        $this->actingAs($emma)->post('/portal/education/reports/activities', $payload)->assertRedirect();
        $this->post('/portal/education/reports/activities', $payload)->assertRedirect();
        $entry = EducationReportActivity::sole();
        $this->assertSame($emma->id, (int) $entry->user_id);
        $this->post('/portal/education/reports/activities', array_merge($payload, ['details' => 'Different offer']))->assertStatus(409);
        $this->actingAs($other)->delete('/portal/education/reports/activities/'.$entry->id)->assertNotFound();
        $this->assertSame(0, $this->report($other)['personalReport']['counts']['enrolment']['events']);
        $this->actingAs($emma)->delete('/portal/education/reports/activities/'.$entry->id)->assertRedirect();
        $this->assertSoftDeleted('education_report_activities', ['id' => $entry->id]);
        $this->post('/portal/education/reports/activities', $payload)->assertStatus(409);
        $this->assertSame(0, $this->report($emma)['personalReport']['counts']['enrolment']['events']);
    }

    public function test_invalid_dates_details_and_unrelated_clients_are_rejected(): void
    {
        $emma = $this->staff();
        $student = $this->client();
        $this->actingAs($emma)->postJson('/portal/education/reports/activities',
            $this->payload($student, ['occurred_on' => '2026-11-13']))->assertUnprocessable();
        $this->postJson('/portal/education/reports/activities',
            $this->payload($student, ['kind' => 'enrolment', 'details' => '']))->assertUnprocessable();
        $this->postJson('/portal/education/reports/activities',
            $this->payload($student, ['kind' => 'unknown']))->assertUnprocessable();
        $immigration = $this->client(['is_student' => false, 'is_immigration_case' => true]);
        $this->postJson('/portal/education/reports/activities', $this->payload($immigration))->assertNotFound();
        $this->assertDatabaseCount('education_report_activities', 0);
    }

    public function test_search_and_mutations_deny_external_and_ungranted_portal_users(): void
    {
        $student = $this->client();
        foreach (['lead', 'agent', 'sub_agent', 'revoked_lead', 'finance', 'immigration'] as $role) {
            $extra = in_array($role, ['finance', 'immigration']) ? [] : ['portal_access' => ['education']];
            $this->actingAs($this->staff(['role' => $role] + $extra))
                ->getJson('/portal/education/reports/clients?q=Synthetic')->assertForbidden();
            $this->postJson('/portal/education/reports/activities', $this->payload($student))->assertForbidden();
            $this->postJson('/portal/education/reports/personal-notes', ['week_start' => '2026-11-09'])->assertForbidden();
        }
        $this->actingAs($this->staff())->getJson('/portal/education/reports/clients?q=Synthetic')->assertOk()
            ->assertJsonPath('clients.0.id', $student->id);
    }

    public function test_existing_english_learner_can_be_linked_to_named_accomplishments(): void
    {
        $employee = $this->staff();
        $learner = $this->client(['first_name' => 'English Learner', 'is_student' => false, 'english_stage' => 'Proposal Sent']);
        $this->actingAs($employee)->getJson('/portal/education/reports/clients?q=English%20Learner')
            ->assertOk()->assertJsonPath('clients.0.id', $learner->id);
        $this->post('/portal/education/reports/activities', $this->payload($learner, ['kind' => 'follow_up']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $entry = $this->report($employee)['personalReport']['entries']['data'][0];
        $this->assertSame($learner->id, $entry['lead_id']);
        $this->assertFalse($entry['external']);
    }

    public function test_prospect_on_education_leads_list_can_be_linked_even_after_immigration_triage(): void
    {
        $prospect = $this->client(['first_name' => 'Shared Prospect', 'is_student' => false, 'immigration_stage' => 'Qualified', 'status' => 'Qualified']);
        $this->actingAs($this->staff())->getJson('/portal/education/reports/clients?q=Shared%20Prospect')
            ->assertOk()->assertJsonPath('clients.0.id', $prospect->id);
        $this->post('/portal/education/reports/activities', $this->payload($prospect, ['kind' => 'follow_up']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($prospect->id, EducationReportActivity::sole()->lead_id);
    }

    public function test_date_filters_and_pagination_keep_all_repeated_offers_and_proposals(): void
    {
        $emma = $this->staff();
        $student = $this->client();
        for ($i = 0; $i < 31; $i++) {
            EducationReportActivity::create($this->payload($student, ['kind' => 'offer', 'user_id' => $emma->id,
                'occurred_on' => '2026-11-12', 'details' => 'Offer '.$i]));
        }
        EducationReportActivity::create($this->payload($student, ['kind' => 'proposal', 'user_id' => $emma->id,
            'occurred_on' => '2026-11-11']));
        $p = $this->report($emma, '?preset=today')['personalReport'];
        $this->assertSame(31, $p['counts']['offer']['events']);
        $this->assertSame(1, $p['counts']['offer']['clients']);
        $this->assertSame(0, $p['counts']['proposal']['events']);
        $this->assertCount(30, $p['entries']['data']);
        $this->assertSame(2, $p['entries']['last_page']);
        $this->assertCount(1, $this->report($emma, '?preset=today&activity_page=2')['personalReport']['entries']['data']);
        $this->assertSame(1, $this->report($emma)['personalReport']['counts']['proposal']['events']);
        $lastPage = $this->report($emma, '?preset=today&activity_page=2')['personalReport']['entries']['data'];
        $this->actingAs($emma)->delete('/portal/education/reports/activities/'.$lastPage[0]['id'])->assertRedirect();
        $afterRemoval = $this->report($emma, '?preset=today&activity_page=2')['personalReport'];
        $this->assertSame(1, $afterRemoval['entries']['current_page']);
        $this->assertCount(30, $afterRemoval['entries']['data']);

    }

    public function test_owners_can_correct_an_entry_in_place_and_others_are_counted_and_filterable(): void
    {
        $owner = $this->staff();
        $other = $this->staff();
        $student = $this->client();
        $payload = $this->payload($student);
        $this->actingAs($owner)->post('/portal/education/reports/activities', $payload)->assertSessionHasNoErrors();
        $entry = EducationReportActivity::sole();
        $url = '/portal/education/reports/activities/'.$entry->id;
        $changes = ['kind' => 'other', 'occurred_on' => '2026-11-12', 'details' => 'Provided application guidance', 'edit_version' => $entry->editVersion()];

        $this->actingAs($other)->patchJson($url, $changes)->assertNotFound();
        $this->actingAs($owner)->patchJson($url, array_replace($changes, ['occurred_on' => '2026-11-13']))->assertUnprocessable();
        $this->assertSame('enrolment', $entry->fresh()->kind);
        $this->patch($url, $changes + ['user_id' => $other->id, 'submission_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->patchJson($url, [...$changes, 'occurred_on' => '2026-11-10'])
            ->assertUnprocessable()->assertJsonValidationErrors('edit_version');

        $entry->refresh();
        $this->assertSame($owner->id, (int) $entry->user_id);
        $this->assertSame($student->id, (int) $entry->lead_id);
        $this->assertSame($payload['submission_key'], $entry->submission_key);
        $this->assertDatabaseCount('education_report_activities', 1);
        $report = $this->report($owner, '?preset=today&activity_kind=other')['personalReport'];
        $this->assertSame('Others', $report['kinds']['other']);
        $this->assertSame(1, $report['counts']['other']['events']);
        $this->assertSame('other', $report['activity_kind']);
        $this->assertSame($entry->id, $report['entries']['data'][0]['id']);
        $this->assertSame($changes['details'], $report['entries']['data'][0]['details']);
        $this->assertSame(0, $this->report($owner)['personalReport']['counts']['enrolment']['events']);
        $this->assertSame(0, $this->report($other)['personalReport']['counts']['other']['events']);

        $this->actingAs($owner)->post('/portal/education/reports/activities', $this->payload($student, $changes))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('education_report_activities', 2);
    }

    public function test_edits_preserve_unavailable_client_links_and_keep_private_text_out_of_the_audit_log(): void
    {
        $owner = $this->staff();
        $student = $this->client();
        $this->actingAs($owner)->post('/portal/education/reports/activities', $this->payload($student))->assertSessionHasNoErrors();
        $entry = EducationReportActivity::sole();
        $url = '/portal/education/reports/activities/'.$entry->id;
        $student->update(['is_student' => false, 'is_immigration_case' => true]);

        $row = $this->report($owner)['personalReport']['entries']['data'][0];
        $this->assertNull($row['lead_id']);
        $this->assertSame('Client no longer available in Education', $row['client']);
        $changes = ['kind' => 'follow_up', 'occurred_on' => '2026-11-12', 'details' => 'Private activity details', 'edit_version' => $row['edit_version']];
        $this->patch($url, $changes)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($student->id, (int) $entry->fresh()->lead_id);
        $changes['edit_version'] = $entry->fresh()->editVersion();
        $this->patchJson($url, $changes + ['lead_id' => $student->id])->assertNotFound();

        $this->patch($url, array_replace($changes, ['kind' => 'other', 'client_name' => 'Private entered name']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($entry->fresh()->lead_id);
        $this->assertSame('Private entered name', $entry->fresh()->client_name);

        $logs = ActivityLog::where('action', 'education_report_activity.updated')->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertArrayNotHasKey('details', $log->properties['changes']);
            $this->assertArrayNotHasKey('client_name', $log->properties['changes']);
        }
    }

    public function test_contact_dates_use_new_zealand_midnight_and_exclude_future_logs(): void
    {
        $emma = $this->staff();
        $beforeMidnight = $this->client(['is_student' => false, 'status' => 'Contact Attempted']);
        $atMidnight = $this->client(['is_student' => false, 'status' => 'Contact Attempted']);
        $future = $this->client(['is_student' => false, 'status' => 'Contact Attempted']);
        $this->statusLog($emma, $beforeMidnight, 'Contact Attempted', '2026-11-11 10:59:59');
        $this->statusLog($emma, $atMidnight, 'Contact Attempted', '2026-11-11 11:00:00');
        $this->statusLog($emma, $future, 'Contact Attempted', '2026-11-12 01:00:00');
        $rows = $this->report($emma, '?preset=today')['personalReport']['contacts']['Contact Attempted'];
        $this->assertSame([$atMidnight->id], array_column($rows, 'id'));
    }

    public function test_named_external_leads_and_repeated_follow_ups_keep_names_dates_and_totals_without_creating_leads(): void
    {
        $emma = $this->staff();
        $before = Lead::count();
        $payload = ['kind' => 'new_lead', 'client_name' => 'External Person', 'occurred_on' => '2026-11-10', 'submission_key' => (string) Str::uuid()];
        $this->actingAs($emma)->post('/portal/education/reports/activities', $payload)->assertSessionHasNoErrors();
        $this->post('/portal/education/reports/activities', $payload)->assertSessionHasNoErrors();
        for ($i = 0; $i < 10; $i++) {
            $this->post('/portal/education/reports/activities', array_merge($payload, [
                'kind' => 'follow_up', 'client_name' => $i % 2 ? 'external   person' : 'External Person',
                'occurred_on' => $i % 2 ? '2026-11-11' : '2026-11-12', 'submission_key' => (string) Str::uuid(),
            ]))->assertSessionHasNoErrors();
        }
        $p = $this->report($emma)['personalReport'];
        $this->assertSame(1, $p['counts']['new_lead']['events']);
        $this->assertSame(10, $p['counts']['follow_up']['events']);
        $this->assertSame(1, $p['counts']['follow_up']['clients']);
        $this->assertCount(11, $p['entries']['data']);
        $this->assertTrue($p['entries']['data'][0]['external']);
        $this->assertSame($before, Lead::count());
        $today = $this->report($emma, '?preset=today&activity_kind=follow_up')['personalReport'];
        $this->assertCount(5, $today['entries']['data']);
        $this->assertSame('follow_up', $today['activity_kind']);
        $other = $this->report($this->staff())['personalReport'];
        $this->assertSame(0, $other['counts']['follow_up']['events']);
        $this->assertCount(0, $other['entries']['data']);
        Mail::assertNothingSent(); Notification::assertNothingSent();
    }

    public function test_reported_status_events_keep_the_stage_unchanged_and_filter_lists_without_losing_totals(): void
    {
        $emma = $this->staff();
        $student = $this->client();
        $before = $student->fresh()->getAttributes();
        foreach (['Conditional Offer', 'School Enrolment', 'School Enrolment'] as $status) {
            $this->actingAs($emma)->post('/portal/education/reports/activities', $this->payload($student, [
                'kind' => 'status_update', 'reported_status' => $status, 'details' => 'Additional school/offer evidence',
            ]))->assertSessionHasNoErrors();
        }
        $this->post('/portal/education/reports/activities', $this->payload($student, ['kind' => 'follow_up']))->assertSessionHasNoErrors();
        $p = $this->report($emma, '?preset=this_week&activity_kind=status_update')['personalReport'];
        $this->assertSame(3, $p['counts']['status_update']['events']);
        $this->assertSame(1, $p['counts']['status_update']['clients']);
        $this->assertSame(1, $p['counts']['follow_up']['events']);
        $this->assertCount(3, $p['entries']['data']);
        $this->assertSame('School Enrolment', $p['entries']['data'][0]['reported_status']);
        $this->assertSame($before, $student->fresh()->getAttributes());
        Mail::assertNothingSent(); Mail::assertNothingQueued(); Notification::assertNothingSent();
    }

    public function test_named_activity_validation_and_retry_keys_prevent_ambiguous_or_changed_submissions(): void
    {
        $emma = $this->staff();
        $student = $this->client();
        $payload = ['kind' => 'follow_up', 'client_name' => 'External Person', 'occurred_on' => '2026-11-10', 'submission_key' => (string) Str::uuid()];
        $this->actingAs($emma);
        foreach ([['client_name' => ''], ['client_name' => "\u{2003}"], ['client_name' => str_repeat('x', 161)], ['lead_id' => $student->id], ['lead_id' => $student->id, 'client_name' => '0'],
            ['kind' => 'status_update'], ['kind' => 'status_update', 'reported_status' => 'Unknown', 'details' => 'Context'],
            ['kind' => 'status_update', 'reported_status' => 'School Enrolment', 'details' => '']] as $invalid) {
            $this->postJson('/portal/education/reports/activities', array_merge($payload, $invalid))->assertUnprocessable();
        }
        $this->post('/portal/education/reports/activities', $payload)->assertSessionHasNoErrors();
        $this->postJson('/portal/education/reports/activities', array_merge($payload, ['client_name' => null, 'lead_id' => 0]))->assertNotFound();
        $this->post('/portal/education/reports/activities', array_merge($payload, ['client_name' => 'Someone else']))->assertStatus(409);
        $this->assertDatabaseCount('education_report_activities', 1);
        $this->actingAs($this->staff(['role' => 'finance']))->postJson('/portal/education/reports/activities', array_merge($payload, ['submission_key' => (string) Str::uuid()]))->assertForbidden();
    }
    public function test_daily_counts_cover_all_pages_and_follow_owner_range_kind_and_deletion_scope(): void
    {
        $owner=$this->staff();$other=$this->staff();$student=$this->client();
        for($i=0;$i<35;$i++) EducationReportActivity::create($this->payload($student,['user_id'=>$owner->id,'kind'=>'called','occurred_on'=>'2026-11-12']));
        for($i=0;$i<2;$i++) EducationReportActivity::create($this->payload($student,['user_id'=>$owner->id,'kind'=>'messaged','occurred_on'=>'2026-11-11']));
        EducationReportActivity::create($this->payload($student,['user_id'=>$other->id,'kind'=>'called','occurred_on'=>'2026-11-12']));
        EducationReportActivity::create($this->payload($student,['user_id'=>$owner->id,'occurred_on'=>'2026-11-08']));
        EducationReportActivity::create($this->payload($student,['user_id'=>$owner->id,'occurred_on'=>'2026-11-13']));
        EducationReportActivity::create($this->payload($student,['user_id'=>$owner->id,'kind'=>'called','occurred_on'=>'2026-11-12']))->delete();
        $first=$this->report($owner)['personalReport'];$next=$this->report($owner,'?preset=this_week&activity_page=2')['personalReport'];
        $this->assertEquals(['2026-11-12'=>35,'2026-11-11'=>2],$first['daily_counts']);
        $this->assertSame($first['daily_counts'],$next['daily_counts']);$this->assertCount(30,$first['entries']['data']);$this->assertCount(7,$next['entries']['data']);
        $filtered=$this->report($owner,'?preset=this_week&activity_kind=called&activity_page=2')['personalReport'];
        $this->assertSame(['2026-11-12'=>35],$filtered['daily_counts']);$this->assertCount(5,$filtered['entries']['data']);
        $this->assertSame(35,$filtered['counts']['called']['events']);$this->assertSame(2,$filtered['counts']['messaged']['events']);
        $this->assertSame(['2026-11-12'=>35],$this->report($owner,'?preset=today')['personalReport']['daily_counts']);
        $this->assertSame(['2026-11-12'=>1],$this->report($other)['personalReport']['daily_counts']);
    }
    public function test_daily_counts_refresh_when_an_owner_moves_or_removes_an_activity(): void
    {
        $owner=$this->staff();$student=$this->client();
        $one=EducationReportActivity::create($this->payload($student,['user_id'=>$owner->id,'kind'=>'called','occurred_on'=>'2026-11-12']));
        EducationReportActivity::create($this->payload($student,['user_id'=>$owner->id,'kind'=>'called','occurred_on'=>'2026-11-11']));
        $this->assertEquals(['2026-11-12'=>1,'2026-11-11'=>1],$this->report($owner)['personalReport']['daily_counts']);
        $this->patch('/portal/education/reports/activities/'.$one->id,['kind'=>'called','occurred_on'=>'2026-11-11','details'=>'Corrected date','edit_version'=>$one->editVersion()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['2026-11-11'=>2],$this->report($owner)['personalReport']['daily_counts']);
        $this->delete('/portal/education/reports/activities/'.$one->id)->assertRedirect();
        $this->assertSame(['2026-11-11'=>1],$this->report($owner)['personalReport']['daily_counts']);
    }
    public function test_no_matching_entries_returns_no_daily_counts(): void
    {
        $owner=$this->staff();$this->assertSame([],$this->report($owner)['personalReport']['daily_counts']);
        EducationReportActivity::create($this->payload($this->client(),['user_id'=>$owner->id,'occurred_on'=>'2026-11-12']));
        $this->assertSame([],$this->report($owner,'?preset=last_week')['personalReport']['daily_counts']);
    }

}
