<?php

namespace Tests\Feature\Communication;

use App\Jobs\SendCampaign;
use App\Mail\TemplatedMessage;
use App\Models\EmailBranding;
use App\Models\EmailCampaign;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\CommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BulkEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_education_readiness_failures_return_flash_errors_without_creating_or_dispatching_campaigns(): void
    {
        Mail::fake();
        Queue::fake();
        $this->actingAs(User::factory()->create(['role' => 'education']));
        $template = $this->tmpl(['department' => 'education', 'is_active' => false]);
        $lead = $this->lead();
        $payload = ['name' => 'Synthetic readiness check', 'template_id' => $template->id,
            'recipient_lead_ids' => [$lead->id], 'action' => 'send_now'];
        $this->from('/portal/education/bulk-email')->post('/portal/education/bulk-email', $payload)
            ->assertRedirect('/portal/education/bulk-email')->assertSessionHas('error', 'Pick an active email template.');
        $template->update(['is_active' => true]);
        $lead->update(['email' => null]);
        $this->post('/portal/education/bulk-email', $payload)->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseCount('email_campaigns', 0);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    private function sales(): User
    {
        return User::factory()->create(['role' => 'sales']);
    }

    private function lead(array $attrs = []): Lead
    {
        return Lead::create(array_merge([
            'first_name' => 'Mara', 'last_name' => 'Cruz', 'email' => 'mara@example.com', 'stage' => 'Qualified',
        ], $attrs));
    }

    private function tmpl(array $attrs = []): MessageTemplate
    {
        return MessageTemplate::create(array_merge([
            'key' => 'promo', 'department' => 'sales', 'name' => 'Promo', 'channels' => ['email'],
            'email_subject' => 'Hi {{first_name}}', 'email_body' => 'Hello {{first_name}}, stage {{stage}}', 'is_active' => true,
        ], $attrs));
    }

    public function test_index_lists_active_email_templates_across_departments_and_emailable_recipients(): void
    {
        $existingCount = MessageTemplate::active()->get()->filter(fn ($t) => $t->hasChannel('email'))->count();
        $this->tmpl(['department' => 'sales']);
        $this->tmpl(['department' => 'education', 'key' => 'edu', 'name' => 'Education']);
        $this->tmpl(['key' => 'inactive', 'name' => 'Inactive', 'is_active' => false]);
        $this->tmpl(['key' => 'sms_only', 'name' => 'SMS only', 'channels' => ['sms']]);
        $this->lead();
        $this->lead(['email' => null]);

        $this->actingAs($this->sales())
            ->get('/portal/sales/bulk-email')
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->component('portal/sales/BulkEmail')
                ->has('templates', $existingCount + 2)
                ->where('templates', fn ($templates) => collect($templates)->pluck('name')->contains('Promo')
                    && collect($templates)->pluck('name')->contains('Education')
                    && ! collect($templates)->pluck('name')->contains('Inactive')
                    && ! collect($templates)->pluck('name')->contains('SMS only'))
                ->has('recipients', 1));
    }

    public function test_send_now_creates_campaign_and_dispatches_job(): void
    {
        Queue::fake();
        $lead = $this->lead();
        $tmpl = $this->tmpl();

        $this->actingAs($this->sales())
            ->post('/portal/sales/bulk-email', [
                'name' => 'June blast', 'template_id' => $tmpl->id,
                'recipient_lead_ids' => [$lead->id], 'action' => 'send_now',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('email_campaigns', ['name' => 'June blast', 'status' => 'sending', 'total_recipients' => 1]);
        Queue::assertPushed(SendCampaign::class);
    }

    public function test_education_new_leads_uses_current_pipeline_status(): void
    {
        $new = $this->lead(['stage' => 'Consultation Done', 'status' => 'New Leads']);
        $contacted = $this->lead(['stage' => 'New Leads', 'status' => 'Contact Attempted']);
        $student = $this->lead(['stage' => 'New Leads', 'status' => 'New Leads', 'is_student' => true]);
        $case = $this->lead(['stage' => 'New Leads', 'status' => 'New Leads', 'is_immigration_case' => true]);

        $this->actingAs(User::factory()->create(['role' => 'education']))
            ->get('/portal/education/bulk-email')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('recipients', 4)
                ->where('recipients', fn ($recipients) => collect($recipients)->pluck('is_new_lead', 'id')->all() === [
                    $new->id => true,
                    $contacted->id => false,
                    $student->id => false,
                    $case->id => false,
                ]));
    }

    public function test_education_rejects_changed_recipient_selection_when_sending_to_new_leads(): void
    {
        Queue::fake();
        $new = $this->lead(['status' => 'New Leads']);
        $contacted = $this->lead(['stage' => 'New Leads', 'status' => 'Contact Attempted']);
        $template = $this->tmpl(['department' => 'education']);

        $this->actingAs(User::factory()->create(['role' => 'education']));
        $campaign = [
            'name' => 'Welcome', 'template_id' => $template->id, 'new_leads_only' => true,
            'recipient_lead_ids' => [$new->id, $contacted->id], 'action' => 'send_now',
        ];

        $this->post('/portal/education/bulk-email', $campaign)->assertSessionHasErrors('recipient_lead_ids');
        $this->assertDatabaseCount('email_campaigns', 0);
        Queue::assertNotPushed(SendCampaign::class);

        $this->post('/portal/education/bulk-email', array_replace($campaign, ['recipient_lead_ids' => [$new->id]]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->assertSame([$new->id], EmailCampaign::sole()->recipient_lead_ids);
        Queue::assertPushed(SendCampaign::class, 1);
    }

    public function test_schedule_stores_future_campaign_without_dispatching(): void
    {
        Queue::fake();
        $lead = $this->lead();
        $tmpl = $this->tmpl();

        $this->actingAs($this->sales())
            ->post('/portal/sales/bulk-email', [
                'name' => 'Later', 'template_id' => $tmpl->id, 'recipient_lead_ids' => [$lead->id],
                'action' => 'schedule', 'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('email_campaigns', [
            'name' => 'Later', 'status' => 'scheduled', 'new_leads_only' => false, 'skipped_count' => 0,
        ]);
        Queue::assertNotPushed(SendCampaign::class);
    }

    public function test_scheduled_education_new_leads_campaign_skips_people_who_leave_new_leads(): void
    {
        Mail::fake();
        $template = $this->tmpl(['department' => 'education']);
        $new = $this->lead(['email' => 'new@example.com', 'status' => 'New Leads']);
        $contacted = $this->lead(['email' => 'contacted@example.com', 'status' => 'New Leads', 'stage' => 'New Leads']);
        $student = $this->lead(['email' => 'student@example.com', 'status' => 'New Leads']);
        $notSelected = $this->lead(['email' => 'not-selected@example.com', 'status' => 'Contact Attempted']);
        $education = User::factory()->create(['role' => 'education']);

        $this->actingAs($education)->post('/portal/education/bulk-email', [
            'name' => 'Welcome tomorrow', 'template_id' => $template->id, 'new_leads_only' => true,
            'recipient_lead_ids' => [$new->id, $contacted->id, $student->id],
            'action' => 'schedule', 'scheduled_at' => now()->addHour()->toDateTimeString(),
        ])->assertSessionHas('success');
        Mail::assertNothingQueued();

        $contacted->update(['status' => 'Contact Attempted']);
        $student->update(['is_student' => true]);
        $notSelected->update(['status' => 'New Leads']);
        $this->travel(2)->hours();
        $this->artisan('campaigns:dispatch-due')->assertSuccessful();

        Mail::assertQueued(TemplatedMessage::class, 1);
        Mail::assertQueued(TemplatedMessage::class, fn (TemplatedMessage $mail) => $mail->hasTo($new->email));
        $campaign = EmailCampaign::sole();
        $this->assertTrue($campaign->new_leads_only);
        $this->get("/portal/education/bulk-email/{$campaign->id}")->assertInertia(fn ($page) => $page
            ->where('campaign.sent', 1)
            ->where('campaign.failed', 0)
            ->where('campaign.skipped', 2)
            ->where('recipients', fn ($recipients) => collect($recipients)->where('status', 'skipped')
                ->filter(fn ($recipient) => str_contains($recipient['error'], 'no longer in New Leads'))->count() === 2));
    }

    public function test_new_leads_campaign_with_no_eligible_recipients_completes_as_skipped(): void
    {
        Mail::fake();
        $lead = $this->lead(['status' => 'New Leads']);
        $campaign = EmailCampaign::create([
            'name' => 'Welcome tomorrow', 'department' => 'education', 'subject' => 'Welcome',
            'body' => 'Hello', 'status' => 'sending', 'new_leads_only' => true,
            'total_recipients' => 1, 'recipient_lead_ids' => [$lead->id],
        ]);
        $lead->delete();

        $job = new SendCampaign($campaign->id);
        $job->handle(app(CommunicationService::class));
        $job->handle(app(CommunicationService::class));

        Mail::assertNothingQueued();
        $campaign->refresh();
        $this->assertSame(EmailCampaign::STATUS_SKIPPED, $campaign->status);
        $this->assertSame(1, $campaign->skipped_count);
        $this->assertSame(1, $campaign->logs()->count());
    }

    public function test_only_emailable_recipients_are_snapshotted(): void
    {
        Queue::fake();
        $with = $this->lead(['email' => 'has@example.com']);
        $without = $this->lead(['email' => null]);
        $tmpl = $this->tmpl();

        $this->actingAs($this->sales())->post('/portal/sales/bulk-email', [
            'name' => 'Mix', 'template_id' => $tmpl->id,
            'recipient_lead_ids' => [$with->id, $without->id], 'action' => 'send_now',
        ])->assertRedirect();

        $campaign = EmailCampaign::first();
        $this->assertSame(1, $campaign->total_recipients);
        $this->assertSame([$with->id], $campaign->recipient_lead_ids);
    }

    public function test_can_use_another_departments_template_without_changing_campaign_ownership(): void
    {
        Queue::fake();
        $lead = $this->lead();
        $edu = $this->tmpl(['department' => 'education', 'key' => 'edu']);

        $this->actingAs($this->sales())->post('/portal/sales/bulk-email', [
            'name' => 'X', 'template_id' => $edu->id, 'recipient_lead_ids' => [$lead->id], 'action' => 'send_now',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('email_campaigns', [
            'name' => 'X', 'department' => 'sales', 'template_id' => $edu->id,
            'status' => 'sending', 'total_recipients' => 1,
        ]);
        Queue::assertPushed(SendCampaign::class, 1);
    }

    public function test_scheduled_campaign_can_be_canceled(): void
    {
        $campaign = EmailCampaign::create([
            'name' => 'Sched', 'department' => 'sales', 'subject' => 'S', 'body' => 'B',
            'status' => 'scheduled', 'scheduled_at' => now()->addDay(), 'total_recipients' => 1, 'recipient_lead_ids' => [1],
        ]);

        $this->actingAs($this->sales())
            ->post("/portal/sales/bulk-email/{$campaign->id}/cancel")
            ->assertRedirect();

        $this->assertSame('canceled', $campaign->fresh()->status);
    }

    public function test_dispatch_due_command_fires_due_campaigns(): void
    {
        Queue::fake();
        EmailCampaign::create([
            'name' => 'Due', 'department' => 'sales', 'subject' => 'S', 'body' => 'B',
            'status' => 'scheduled', 'scheduled_at' => now()->subMinute(), 'total_recipients' => 1, 'recipient_lead_ids' => [1],
        ]);
        EmailCampaign::create([
            'name' => 'Future', 'department' => 'sales', 'subject' => 'S', 'body' => 'B',
            'status' => 'scheduled', 'scheduled_at' => now()->addHour(), 'total_recipients' => 1, 'recipient_lead_ids' => [1],
        ]);

        $this->artisan('campaigns:dispatch-due')->assertSuccessful();

        Queue::assertPushed(SendCampaign::class, 1);
        $this->assertSame('sending', EmailCampaign::where('name', 'Due')->first()->status);
        $this->assertSame('scheduled', EmailCampaign::where('name', 'Future')->first()->status);
    }

    public function test_campaign_emails_keep_each_templates_reply_to_or_use_the_existing_fallback(): void
    {
        Mail::fake();
        config(['services.contact.reply_to' => 'shared@example.com']);
        $lead = $this->lead();
        $replyHeaders = [
            ['Luv, eP', 'holiday@example.com'],
            ['Education Team', 'education@example.com'],
            [null, null],
        ];

        foreach ($replyHeaders as $index => [$name, $address]) {
            $template = $this->tmpl([
                'key' => 'reply-to-check-'.$index,
                'from_email' => 'verified-sender@example.com',
                'from_name' => 'eP Team',
                'reply_to_email' => $address,
                'reply_to_name' => $name,
            ]);
            $campaign = EmailCampaign::create([
                'name' => 'Reply-To check', 'department' => 'sales', 'template_id' => $template->id,
                'subject' => $template->email_subject, 'body' => $template->email_body,
                'status' => 'sending', 'total_recipients' => 1, 'recipient_lead_ids' => [$lead->id],
            ]);

            (new SendCampaign($campaign->id))->handle(app(CommunicationService::class));
        }

        Mail::assertQueued(TemplatedMessage::class, 3);
        foreach (Mail::queued(TemplatedMessage::class)->values() as $index => $mail) {
            [$name, $address] = $replyHeaders[$index];
            $envelope = $mail->envelope();
            $this->assertCount(1, $envelope->replyTo);
            $this->assertSame($address ?? 'shared@example.com', $envelope->replyTo[0]->address);
            $this->assertSame($name, $envelope->replyTo[0]->name);
            $this->assertSame('verified-sender@example.com', $envelope->from->address);
            $this->assertSame('eP Team', $envelope->from->name);
        }
    }

    public function test_bulk_email_restart_preserves_already_accepted_recipients_and_reports_queued_separately(): void
    {
        Mail::fake();
        $accepted = $this->lead(['email' => 'accepted@example.test']);
        $queued = $this->lead(['email' => 'queued@example.test']);
        $campaign = EmailCampaign::create([
            'name' => 'Retry test', 'department' => 'sales', 'subject' => 'Hello',
            'body' => 'Bulk email', 'status' => 'sending',
            'total_recipients' => 2, 'recipient_lead_ids' => [$accepted->id, $queued->id],
        ]);
        $campaign->logs()->create([
            'channel' => 'email', 'status' => 'sent', 'recipient_type' => 'lead',
            'recipient_id' => $accepted->id, 'recipient_address' => $accepted->email,
        ]);

        (new SendCampaign($campaign->id))->handle(app(CommunicationService::class));

        Mail::assertQueued(TemplatedMessage::class, 1);
        $this->assertSame(2, $campaign->logs()->count());
        $this->actingAs($this->sales())->get("/portal/sales/bulk-email/{$campaign->id}")
            ->assertOk()->assertInertia(fn ($page) => $page->where('campaign.accepted', 1)->where('campaign.queued', 1));
    }

    public function test_bulk_email_reconciles_brevo_events_without_overwriting_sent_mail_from_other_features(): void
    {
        config([
            'services.brevo.sms_key' => 'synthetic-provider-key',
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => 'smtp-relay.brevo.com', 'port' => 587],
        ]);
        \Illuminate\Support\Facades\Http::fake([
            'api.brevo.com/v3/smtp/statistics/events*' => \Illuminate\Support\Facades\Http::response(['events' => [
                ['event' => 'delivered', 'messageId' => '<mail-1@example.test>', 'email' => 'client@example.test'],
                ['event' => 'deferred', 'messageId' => '<mail-1@example.test>', 'email' => 'client@example.test'],
                ['event' => 'deferred', 'messageId' => 'mail-2@example.test', 'email' => 'client@example.test'],
                ['event' => 'blocked', 'messageId' => 'mail-3@example.test', 'email' => 'client@example.test'],
                ['event' => 'delivered', 'messageId' => 'mail-4@example.test', 'email' => 'different@example.test'],
                ['event' => 'delivered', 'messageId' => 'mail-5@example.test', 'email' => 'client@example.test'],
            ]]),
        ]);
        $campaign = EmailCampaign::create([
            'name' => 'Delivery check', 'department' => 'sales', 'subject' => 'Hello', 'body' => 'Bulk email',
        ]);
        $logs = collect(range(1, 5))->map(fn ($id) => \App\Models\MessageLog::create([
            'campaign_id' => $id === 5 ? null : $campaign->id,
            'channel' => 'email', 'status' => 'sent', 'recipient_address' => 'client@example.test',
            'provider_message_id' => "mail-{$id}@example.test", 'sent_at' => now(),
        ]));

        $this->artisan('campaigns:sync-email-delivery')->assertSuccessful();
        $this->assertSame(['delivered', 'deferred', 'blocked', 'sent', 'sent'], $logs->map(fn ($log) => $log->fresh()->status)->all());
    }

    public function test_job_sends_personalised_emails_and_tallies(): void
    {
        Mail::fake();
        $a = $this->lead(['email' => 'a@example.com', 'first_name' => 'Ann']);
        $b = $this->lead(['email' => 'b@example.com', 'first_name' => 'Bob']);

        $campaign = EmailCampaign::create([
            'name' => 'Run', 'department' => 'sales', 'subject' => 'Hi {{first_name}}',
            'template_id' => $this->tmpl(['branding' => EmailBranding::NONE])->id,
            'body' => 'Hello {{first_name}}', 'status' => 'sending',
            'total_recipients' => 2, 'recipient_lead_ids' => [$a->id, $b->id],
        ]);

        (new SendCampaign($campaign->id))->handle(app(CommunicationService::class));

        Mail::assertQueued(TemplatedMessage::class, fn (TemplatedMessage $mail) => $mail->branding === EmailBranding::NONE);
        Mail::assertQueued(TemplatedMessage::class, 2);
        $campaign->refresh();
        $this->assertSame('sent', $campaign->status);
        $this->assertSame(2, $campaign->sent_count);
        $this->assertDatabaseHas('message_logs', ['campaign_id' => $campaign->id, 'recipient_address' => 'a@example.com']);
    }
}
