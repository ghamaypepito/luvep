<?php

namespace Tests\Feature;

use App\Mail\TemplatedMessage;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ComposeEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_education_compose_offers_active_email_templates_from_the_shared_library(): void
    {
        $welcome = MessageTemplate::create([
            'name' => 'Education Welcome', 'department' => 'sales', 'channels' => ['email'],
            'email_subject' => 'Welcome, {{first_name}}', 'email_body' => '<p>Welcome to Luvep</p>',
            'is_active' => true,
        ]);
        $draft = MessageTemplate::create([
            'name' => 'Welcome Draft', 'department' => 'education', 'channels' => ['email'],
            'email_body' => '<p>Draft</p>', 'is_active' => false,
        ]);
        $sms = MessageTemplate::create([
            'name' => 'Welcome SMS', 'department' => 'education', 'channels' => ['sms'],
            'sms_body' => 'Welcome', 'is_active' => true,
        ]);
        $legacy = MessageTemplate::create([
            'name' => 'Tracker welcome', 'department' => 'education', 'channels' => ['email'],
            'email_body' => '[Open your tracker]({{tracker_url}})', 'is_active' => true,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'education']))
            ->get('/portal/education/compose')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('portal/education/Compose')
                ->where('canCc', true)
                ->where('templates', function ($templates) use ($welcome, $draft, $sms, $legacy) {
                    $byId = collect($templates)->keyBy('id');

                    return $byId->has($welcome->id)
                        && $byId[$welcome->id]['email_subject'] === 'Welcome, {{first_name}}'
                        && $byId[$welcome->id]['email_body'] === '<p>Welcome to Luvep</p>'
                        && str_contains($byId[$legacy->id]['email_body'] ?? '', '<a href="{{tracker_url}}">Open your tracker</a>')
                        && ! $byId->has($draft->id)
                        && ! $byId->has($sms->id);
                }));
    }

    public function test_compose_sends_to_a_lead_and_a_typed_address_and_logs_each(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $lead = Lead::create(['first_name' => 'Angi', 'last_name' => 'L', 'email' => 'angi@example.com']);

        $this->actingAs($admin)->post('/admin/email/compose/send', [
            'lead_ids' => [$lead->id],
            'emails' => ['someone@external.com'],
            'subject' => 'Hi {{first.name}}',
            'body' => '<p>Hello {{<strong>first</strong>.name}}</p>',
        ])->assertRedirect();

        // One log per recipient, tagged source=compose.
        $this->assertSame(2, MessageLog::where('source', 'compose')->count());
        $this->assertSame(1, MessageLog::where('source', 'compose')->where('recipient_type', 'lead')->where('recipient_id', $lead->id)->count());
        $this->assertSame(1, MessageLog::where('source', 'compose')->where('recipient_type', 'raw')->where('recipient_address', 'someone@external.com')->count());

        Mail::assertQueued(TemplatedMessage::class, fn (TemplatedMessage $m) => $m->hasTo('angi@example.com') && str_contains($m->markdownBody, 'Angi'));
        Mail::assertQueued(TemplatedMessage::class, fn (TemplatedMessage $m) => $m->hasTo('someone@external.com') && ! str_contains($m->markdownBody, '{{'));
    }

    public function test_education_compose_copies_addresses_on_each_personalized_or_typed_send(): void
    {
        Mail::fake();
        $staff = User::factory()->create(['role' => 'education']);
        $lead = Lead::create(['first_name' => 'Sample', 'last_name' => 'Student', 'email' => 'student@example.test']);
        $this->actingAs($staff)->post('/portal/education/compose/send', [
            'lead_ids' => [$lead->id], 'emails' => ['typed@example.test'],
            'cc' => ['COPY@example.test', 'copy@example.test', 'STUDENT@example.test'],
            'subject' => 'Hello {{first_name}}', 'body' => '<p>First steps for {{first_name}}</p>',
        ])->assertRedirect()->assertSessionHasNoErrors();

        Mail::assertQueued(TemplatedMessage::class, 2);
        Mail::assertQueued(TemplatedMessage::class, fn (TemplatedMessage $message) =>
            $message->hasTo('student@example.test') && ! $message->hasTo('copy@example.test')
            && array_column($message->envelope()->cc, 'address') === ['copy@example.test']
            && str_contains($message->markdownBody, 'Sample'));
        Mail::assertQueued(TemplatedMessage::class, fn (TemplatedMessage $message) =>
            $message->hasTo('typed@example.test')
            && array_column($message->envelope()->cc, 'address') === ['copy@example.test', 'student@example.test']
            && ! str_contains($message->markdownBody, '{{'));
        $this->assertDatabaseCount('message_logs', 2);
    }

    public function test_compose_rejects_invalid_cc_and_keeps_it_out_of_other_workflows(): void
    {
        Mail::fake();
        $education = User::factory()->create(['role' => 'education']);
        $affiliate = User::factory()->create(['role' => 'agent', 'portal_access' => ['education']]);
        $payload = ['emails' => ['recipient@example.test'], 'body' => '<p>Test only</p>'];
        $educationPath = '/portal/education/compose/send';
        $validCc = ['cc' => ['copy@example.test']];

        $this->actingAs($education)->post($educationPath, $payload + ['cc' => ['invalid-address']])->assertInvalid('cc.0');
        $this->post($educationPath, $payload + ['cc' => array_fill(0, 11, 'copy@example.test')])->assertInvalid('cc');
        $this->post($educationPath, ['body' => $payload['body']] + $validCc)->assertInvalid('error');
        $this->post($educationPath, $payload + $validCc + ['partner_id' => $affiliate->id])->assertInvalid('cc');
        $this->actingAs($affiliate)->post($educationPath, $payload + $validCc)->assertInvalid('cc');
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post('/admin/email/compose/send', $payload + $validCc)->assertInvalid('cc');
        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('message_logs', 0);
    }

    public function test_immigration_compose_copies_distinct_addresses_across_selected_and_typed_recipients(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create(['role' => 'immigration']));
        $lead = Lead::create(['first_name' => 'QA', 'last_name' => 'Lead', 'email' => 'lead@example.test']);
        $path = '/portal/immigration/compose';
        $this->get($path)->assertOk()->assertInertia(fn ($page) => $page->where('canCc', true));
        $payload = ['emails' => ['to@example.test'], 'body' => '<p>QA</p>'];

        $this->post($path.'/send', $payload + ['cc' => ['invalid-address']])->assertInvalid('cc.0');
        Mail::assertNothingOutgoing();
        $this->post($path.'/send', $payload + ['subject' => 'Without CC'])->assertSessionHasNoErrors();
        $this->post($path.'/send', $payload + [
            'lead_ids' => [$lead->id], 'subject' => 'With CC',
            'cc' => ['COPY@example.test', 'copy@example.test', 'extra@example.test', 'TO@example.test', 'LEAD@example.test'],
        ])->assertSessionHasNoErrors();

        Mail::assertQueuedCount(3);
        Mail::assertQueued(TemplatedMessage::class, fn ($mail) => $mail->hasTo('to@example.test')
            && $mail->envelope()->subject === 'Without CC' && $mail->envelope()->cc === []);
        foreach (['to@example.test', 'lead@example.test'] as $to) {
            Mail::assertQueued(TemplatedMessage::class, fn ($mail) => $mail->hasTo($to)
                && array_column($mail->envelope()->cc, 'address') === ['copy@example.test', 'extra@example.test']);
        }
    }

    public function test_compose_requires_at_least_one_recipient(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/admin/email/compose/send', [
            'subject' => 'Hi', 'body' => '<p>x</p>',
        ])->assertSessionHasErrors('error');
    }
}
