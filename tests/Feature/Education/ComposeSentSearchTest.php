<?php

namespace Tests\Feature\Education;

use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ComposeSentSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_education_search_finds_older_mail_by_full_name_address_or_literal_subject(): void
    {
        $staff = User::factory()->create(['role' => 'education']);
        $lead = Lead::create(['first_name' => 'Jamie', 'last_name' => 'Reyes', 'email' => 'jamie@example.test']);
        $old = $this->log($staff, [
            'recipient_type' => 'lead', 'recipient_id' => $lead->id, 'recipient_address' => $lead->email,
            'subject' => 'Original 100% enrolment update',
        ]);
        $old->forceFill(['created_at' => now()->subMonth()])->save();
        for ($i = 0; $i < 101; $i++) {
            $this->log($staff, ['subject' => 'Recent 1000 enrolment update']);
        }
        $this->log($staff, ['source' => MessageLog::SOURCE_ACCOMMODATION_COMPOSE, 'subject' => $old->subject]);
        $this->log($staff, ['channel' => MessageLog::CHANNEL_SMS, 'subject' => $old->subject]);

        $url = '/portal/education/compose';
        $this->actingAs($staff)->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('sent', 100)
                ->where('sent', fn ($rows) => ! collect($rows)->pluck('id')->contains($old->id))
                ->where('sentSearch', ''));

        foreach (['  JAMIE REYES  ', 'jamie@example.test', '100%'] as $query) {
            $this->get($url.'?'.http_build_query(['sent_search' => $query]))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->has('sent', 1)
                    ->where('sent.0.id', $old->id)->where('sent.0.body', '<p>Test message</p>')
                    ->where('sentSearch', trim($query)));
        }

        $this->get($url.'?sent_search=unmatched')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('sent', 0));
        $this->get($url.'?sent_search=Recent')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('sent', 25)
                ->where('sentPages.previous', null)
                ->where('sentPages.next', fn ($next) => str_contains($next, 'sent_search=Recent')));
        $this->get($url.'?sent_search=Recent&sent_page=5')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('sent', 1)->where('sentPages.next', null));
    }

    public function test_search_preserves_existing_affiliate_scope_and_is_ignored_on_other_portals(): void
    {
        $affiliate = User::factory()->create(['role' => 'agent', 'portal_access' => ['education']]);
        $other = User::factory()->create(['role' => 'agent']);
        $transferred = Lead::create([
            'first_name' => 'Other', 'last_name' => 'Client', 'email' => 'client@example.test', 'agent_id' => $other->id,
        ]);
        $own = $this->log($affiliate);
        $this->log($other);
        $this->log($affiliate, ['recipient_type' => 'lead', 'recipient_id' => $transferred->id]);

        $this->actingAs($affiliate)->get('/portal/education/compose?sent_search=Test')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('sent', 1)->where('sent.0.id', $own->id));

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get('/admin/email/compose?sent_search=unmatched')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('sent', 3)->missing('sentSearch'));
    }

    private function log(User $sender, array $attributes = []): MessageLog
    {
        return MessageLog::create(array_replace([
            'channel' => MessageLog::CHANNEL_EMAIL, 'source' => 'compose', 'recipient_type' => 'raw',
            'recipient_address' => 'demo@example.test', 'subject' => 'Test subject',
            'body' => '<p>Test message</p>', 'status' => MessageLog::STATUS_SENT,
            'triggered_by_user_id' => $sender->id,
        ], $attributes));
    }
}
