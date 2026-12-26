<?php

namespace Tests\Feature;

use App\Models\FinanceReceivable;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnifiedCrmSharedFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_layouts_are_personal_and_summaries_require_profile_access(): void
    {
        Http::fake();
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = Lead::create(['first_name' => 'Fields', 'last_name' => 'Test']);
        $program = fn ($title) => \App\Models\Program::create(['title' => $title, 'level' => 7,
            'category' => 'bachelors', 'status' => 'published']);
        $first = $program('Management');
        $second = $program('Engineering');
        $lead->forceFill(['proposed_program_ids' => [$second->id, $first->id],
            'proposed_program_meta' => [$first->id => ['status' => 'verified', 'note' => 'Confirmed',
                'notes' => [['body' => 'Intake?', 'replies' => [['body' => 'July']]]]]],
            'document_checklist' => ['agree.consultancy' => ['status' => 'accepted']],
            'is_student' => true, 'proposal_review' => ['status' => 'approved']])->saveQuietly();
        $ar = FinanceReceivable::create(['lead_id' => $lead->id, 'invoice_no' => 'INV-80', 'client_name' => 'Test',
            'currency' => 'PHP', 'amount' => 100, 'issue_date' => today(), 'due_date' => today(), 'status' => 'sent']);
        $ar->payments()->create(['amount' => 30, 'paid_on' => today()]);
        $root = '/portal/unified-crm/';
        $input = ['ids' => [$lead->id], 'groups' => ['contracts', 'documents', 'payments', 'programs']];
        $layout = ['key' => 'intake:queue-all', 'grid' => ['extraVisible' => ['shared.balance']]];
        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]));
        $this->postJson($root.'contact-summaries', $input)->assertForbidden();
        $this->postJson($root.'contact-layout', $layout)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin);
        $row = $this->postJson($root.'contact-summaries', $input)->assertOk()->json()[$lead->id];
        $this->assertSame(['Engineering', 'Management'], array_column($row['programs'], 'proposedPrograms'));
        $this->assertSame(['Not reviewed', 'Verified'], array_column($row['programs'], 'verificationStatus'));
        $this->assertSame('Level 7', $row['programs'][1]['qualificationLevels']);
        $this->assertSame(['', 'Confirmed · Intake? · July'], array_column($row['programs'], 'programNotes'));
        $this->postJson($root.'contact-summaries', ['ids' => [$lead->id], 'groups' => ['contracts']])
            ->assertOk()->assertJsonMissingPath($lead->id.'.programs');
        $this->assertSame('PHP 70.00', $row['balance']);
        $this->assertSame('approved', $row['proposalStatus']);
        $this->assertStringStartsWith('1 / ', $row['documentProgress']);
        $this->postJson($root.'contact-layout', $layout)->assertOk();
        $scroll = ['key' => 'organize-scroll:intake:queue-all', 'grid' => ['top' => 324]];
        $this->postJson($root.'contact-layout', $scroll)->assertOk();
        $lastView = ['page' => 5, 'viewId' => 'queue-unassigned', 'opened' => 1720000000000];
        $this->postJson($root.'contact-layout', ['key' => 'last-view:triage', 'grid' => $lastView])->assertOk();
        $sidebar = ['triage' => ['mine' => true], '0' => ['shared' => true], 'servicesCollapsed' => true];
        $this->postJson($root.'contact-layout', ['key' => 'sidebar-groups', 'grid' => $sidebar])->assertOk();
        $this->getJson($root.'data')->assertOk()
            ->assertJsonPath('personalLayouts.sidebar-groups', $sidebar)
            ->assertJsonPath('personalLayouts.intake:queue-all', $layout['grid'])
            ->assertJsonPath('personalLayouts.organize-scroll:intake:queue-all.top', 324);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->getJson($root.'data')->assertOk()->assertJsonCount(0, 'personalLayouts');
        $this->actingAs($admin);
        $this->getJson($root.'data')->assertOk()
            ->assertJsonPath('personalLayouts.sidebar-groups', $sidebar)
            ->assertJsonPath('personalLayouts.last-view:triage', $lastView);
    }

    public function test_program_notes_are_scoped_to_the_shortlist_and_preserve_review_data(): void
    {
        Http::fake();
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $lead = Lead::create(['first_name' => 'Program', 'last_name' => 'Test']);
        $lead->forceFill(['proposed_program_ids' => [8, 9], 'proposal_review' => ['status' => 'pending'],
            'proposed_program_meta' => [8 => ['note' => 'Check', 'status' => 'verified'], 9 => ['note' => 'Other']]])->saveQuietly();
        $url = '/portal/unified-crm/leads/'.$lead->id.'/program-notes/';
        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]));
        $this->postJson($url.'8', ['body' => 'No'])->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin);
        $this->get('/portal/unified-crm/education/contacts/'.$lead->id.'/activity')->assertOk();
        $this->get('/portal/unified-crm/triage/view/queue-all')->assertOk();
        $this->postJson($url.'10', ['body' => 'No'])->assertNotFound();
        $this->postJson($url.'8', ['body' => '  '])->assertUnprocessable();
        $edit = ['id' => 'verification', 'original' => 'Check', 'body' => 'Checked'];
        $this->postJson($url.'8', $edit)->assertOk();
        $id = $this->postJson($url.'8', ['body' => 'July'])->assertOk()->json('notes.1.id');
        $change = ['id' => $id, 'original' => 'July', 'body' => 'August'];
        $this->postJson($url.'9', $change)->assertNotFound();
        $this->postJson($url.'8', $change)->assertOk()->assertJsonPath('programNotes', 'Checked · August');
        $this->postJson($url.'8', $change)->assertStatus(409);
        $meta = $lead->refresh()->proposed_program_meta;
        $this->assertSame('Other', $meta[9]['note']);
        $this->assertSame('verified', $meta[8]['status']);
        $this->assertSame($admin->id, $meta[8]['notes'][0]['author_id']);
        $lead->forceFill(['proposal_review' => ['status' => 'approved']])->saveQuietly();
        $this->postJson($url.'8', $edit)->assertForbidden();
    }

    public function test_program_note_activity_tracks_each_author_and_preserves_previous_text(): void
    {
        Http::fake();
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $program = \App\Models\Program::create(['title' => 'Software Engineering', 'level' => 7,
            'category' => 'bachelors', 'status' => 'published']);
        $lead = Lead::create(['first_name' => 'History', 'last_name' => 'Test']);
        $lead->forceFill(['proposed_program_ids' => [$program->id]])->saveQuietly();
        $url = '/portal/unified-crm/leads/'.$lead->id.'/program-notes/'.$program->id;
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true, 'name' => 'First Reviewer']));
        $added = $this->postJson($url, ['body' => 'Check dates'])->assertOk()
            ->assertJsonPath('activity.title', 'Program note added')
            ->assertJsonPath('activity.actor', 'First Reviewer')
            ->assertJsonPath('activity.recordName', 'Software Engineering')
            ->assertJsonPath('activity.changes.0.old', null)
            ->assertJsonPath('activity.changes.0.new', 'Check dates');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true, 'name' => 'Second Reviewer']));
        $input = ['id' => $added->json('notes.0.id'), 'original' => 'Check dates', 'body' => 'Check dates'];
        $this->postJson($url, $input)->assertOk()->assertJsonMissingPath('activity');
        $input['body'] = 'July confirmed';
        $edited = $this->postJson($url, $input)->assertOk()
            ->assertJsonPath('activity.title', 'Program note edited')
            ->assertJsonPath('activity.actor', 'Second Reviewer')
            ->assertJsonPath('activity.kind', 'note')
            ->assertJsonPath('activity.programNote.programId', $program->id)
            ->assertJsonPath('activity.programNote.noteId', $added->json('notes.0.id'))
            ->assertJsonPath('activity.changes.0.old', 'Check dates')
            ->assertJsonPath('activity.changes.0.new', 'July confirmed');
        $this->postJson($url, $input)->assertStatus(409);
        $service = app(\App\Services\UnifiedCrmLeadActivity::class);
        $history = collect($service->history([$lead->id], true)[$lead->id]);
        $this->assertNotContains('Proposed Program Meta', $history->pluck('changes')->flatten(1)->pluck('label'));
        $events = $history->where('kind', 'note')->values()->all();
        $this->assertEquals([$edited->json('activity'), $added->json('activity')], $events);
        $restricted = json_encode($service->history([$lead->id], false));
        $this->assertSame($added->json('activity.programNote'), $edited->json('activity.programNote'));
        $this->assertStringNotContainsString('programNote', $restricted);
        $this->assertStringNotContainsString('Check dates', $restricted);
        $this->assertStringNotContainsString('July confirmed', $restricted);
    }
}
