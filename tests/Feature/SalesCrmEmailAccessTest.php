<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesCrmEmailAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_can_email_assigned_contacts_and_read_only_their_own_contact_threads(): void
    {
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        Setting::set('unified_crm_ghl.sender', 'hello@mail.luvep.com');
        $staff = User::factory()->create([
            'role' => 'sales', 'is_active' => true, 'highlevel_access' => true, 'highlevel_sync_status' => 'active',
        ]);
        $staff->forceFill(['highlevel_sender_email' => 'sales.staff@mail.luvep.com'])->saveQuietly();
        $otherStaff = User::factory()->create(['role' => 'sales']);
        $newLead = function ($email, $assignedTo) {
            $lead = new Lead(['first_name' => 'CRM', 'last_name' => 'Contact', 'email' => $email, 'assigned_to' => $assignedTo]);
            $lead->saveQuietly();

            return $lead;
        };
        $lead = $newLead('contact@example.com', $staff->id);
        $second = $newLead('second@example.com', $staff->id);
        $other = $newLead('other@example.com', $otherStaff->id);
        $unassigned = $newLead('preview-only@example.com', null);

        $membership = 'verified';
        $location = GhlConnection::LOCATION;
        $this->partialMock(UnifiedCrmConnection::class, function ($mock) use (&$membership, $unassigned) {
            $mock->shouldReceive('recipient')->andReturn($unassigned->email);
            $mock->shouldReceive('token')->andReturn('test-token');
            $mock->shouldReceive('checkStaffMembership')->andReturnUsing(function () use (&$membership) {
                return $membership;
            });
        });

        $matchingContacts = [$lead->email => 'contact1', $second->email => 'contact2'];
        $lookedUpEmails = [];
        $sends = [];
        $providerEmail = $lead->email;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$lookedUpEmails, &$sends, &$providerEmail, $matchingContacts, $location, $lead, $second) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/contacts/lookup') {
                $lookedUpEmails[] = $query['email'];
                $id = $matchingContacts[$query['email']];
                return Http::response(['contacts' => [[
                    'id' => $id, 'email' => $id === 'contact1' ? $providerEmail : $second->email, 'locationId' => $location,
                ]]]);
            }
            if ($path === '/conversations/search') {
                $id = $query['contactId'];
                return Http::response(['conversations' => [[
                    'id' => 'conversation'.$id, 'contactId' => $id, 'locationId' => $location,
                ]]]);
            }
            if (preg_match('~^/conversations/conversation(contact[12])/messages$~', $path, $matches)) {
                return Http::response(['messages' => ['messages' => [
                    ['meta' => ['email' => ['messageIds' => ['reply'.$matches[1]]]]],
                ]]]);
            }
            if (preg_match('~^/conversations/messages/email/reply(contact[12])$~', $path, $matches)) {
                $id = $matches[1];
                return Http::response(['emailMessage' => [
                    'id' => 'reply'.$id, 'direction' => 'inbound', 'locationId' => $location, 'contactId' => $id,
                    'threadId' => 'thread'.$id, 'from' => $id === 'contact1' ? $lead->email : $second->email,
                    'subject' => 'Reply for '.$id, 'body' => 'Reply received',
                ]]);
            }
            if ($path === '/conversations/messages' && $request->method() === 'POST') {
                $sends[] = $request->data();
                return Http::response(['emailMessageId' => 'outbound'.count($sends)], 201);
            }
            return Http::response([], 404);
        });

        $this->actingAs($staff)->get('/portal/unified-crm')->assertForbidden();
        $url = fn (Lead $record) => '/portal/sales/leads/'.$record->id.'/crm-email';
        $draft = fn (Lead $record) => ['requestId' => Str::uuid()->toString(), 'to' => $record->email, 'subject' => 'Test', 'body' => 'Body'];
        foreach ([$other, $unassigned] as $blocked) {
            $this->get($url($blocked))->assertForbidden();
            $this->getJson($url($blocked).'/history')->assertForbidden();
            $this->postJson($url($blocked).'/history', $draft($blocked))->assertForbidden();
        }
        $this->assertSame([], $lookedUpEmails);
        $this->get($url($lead))->assertOk()->assertSee('sales.staff@mail.luvep.com');
        $this->getJson($url($lead).'/history')->assertOk()->assertJsonPath('canSend', true)
            ->assertJsonPath('emails.0.incoming', true)->assertJsonPath('emails.0.subject', 'Reply for contact1');
        $this->getJson($url($second).'/history')->assertOk()->assertJsonPath('canSend', true)
            ->assertJsonPath('emails.0.subject', 'Reply for contact2')->assertJsonMissing(['id' => 'replycontact1']);

        $sendUrl = $url($lead).'/history';
        $this->postJson($sendUrl, ['to' => $other->email] + $draft($lead))->assertUnprocessable();
        $this->postJson($sendUrl, ['cc' => [$other->email]] + $draft($lead))->assertUnprocessable();
        $this->postJson($sendUrl, ['mode' => 'forward', 'originalId' => 'replycontact1'] + $draft($lead))->assertUnprocessable();
        $this->postJson($sendUrl, ['mode' => 'reply', 'originalId' => 'replycontact2'] + $draft($lead))->assertUnprocessable();
        $this->assertSame([], $sends);

        $providerEmail = $other->email;
        $this->getJson($sendUrl)->assertOk()->assertJsonPath('canSend', false)->assertJsonCount(0, 'emails');
        $this->postJson($sendUrl, $draft($lead))->assertUnprocessable();
        $providerEmail = $lead->email;
        $this->postJson($sendUrl, $draft($lead))->assertOk()->assertJsonPath('id', 'outbound1');
        $this->postJson($sendUrl, ['mode' => 'reply', 'originalId' => 'replycontact1'] + $draft($lead))
            ->assertOk()->assertJsonPath('id', 'outbound2');
        $this->assertSame('sales.staff@mail.luvep.com', $sends[0]['emailFrom']);
        $this->assertSame($lead->email, $sends[0]['emailTo']);
        $this->assertSame('threadcontact1', $sends[1]['threadId']);

        $this->travel(1)->minutes();
        $lead->forceFill(['assigned_to' => $otherStaff->id])->saveQuietly();
        $this->getJson($sendUrl)->assertForbidden();
        $this->postJson($sendUrl, $draft($lead))->assertForbidden();
        $membership = 'no_access';
        $this->postJson($url($second).'/history', $draft($second))->assertForbidden();
        $this->assertCount(2, $sends);
    }
}
