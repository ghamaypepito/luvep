<?php

namespace Tests\Feature;

use App\Models\PersonalCalendarGoogleConnection;
use App\Models\PersonalCalendarTask;
use App\Models\User;
use App\Services\PersonalTaskGoogleCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PersonalTaskGoogleCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '/admin/my-task-calendar';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.personal_calendar_google.client_id' => 'test-cal-client',
            'services.personal_calendar_google.client_secret' => 'test-cal-secret',
        ]);
        Http::preventStrayRequests();
    }

    public function test_oauth_creates_an_owner_only_connection_and_encrypts_the_refresh_token(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $callback = self::PAGE.'/google/callback';
        $location = $this->actingAs($owner)->get(self::PAGE.'/google/connect')
            ->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('accounts.google.com', parse_url($location, PHP_URL_HOST));
        $this->assertSame(PersonalTaskGoogleCalendar::SCOPE, $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->get($callback.'?state=invalid&code=test-code')->assertForbidden();
        Http::assertNothingSent();

        $location = $this->get(self::PAGE.'/google/connect')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'test-access', 'refresh_token' => 'test-refresh', 'scope' => PersonalTaskGoogleCalendar::SCOPE,
            ]),
            'https://www.googleapis.com/calendar/v3/calendars' => Http::response(['id' => 'test-calendar']),
        ]);
        $this->get($callback.'?'.http_build_query(['state' => $query['state'], 'code' => 'test-code']))
            ->assertRedirect(route('admin.personal-calendar.index'))->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['redirect_uri'] === $query['redirect_uri']
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge']);
        $this->assertSame('test-refresh', PersonalCalendarGoogleConnection::findOrFail($owner->id)->refresh_token);
        $this->assertNotSame('test-refresh', DB::table('personal_calendar_google_connections')->value('refresh_token'));
        $this->get($callback.'?'.http_build_query(['state' => $query['state'], 'code' => 'test-code']))->assertForbidden();
    }

    public function test_reminder_uses_the_task_date_and_updates_the_same_private_event(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $other = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $task = PersonalCalendarTask::create(['user_id' => $owner->id, 'title' => 'QA test reminder', 'due_on' => '2027-01-04']);
        PersonalCalendarGoogleConnection::create(['user_id' => $owner->id, 'calendar_id' => 'test-calendar', 'refresh_token' => 'test-refresh']);
        $endpoint = self::PAGE.'/'.$task->id.'/google-reminder';
        $payload = ['time' => '10:30', 'minutes' => 5];
        $this->actingAs($other)->post($endpoint, $payload)->assertNotFound();
        $this->actingAs($owner)->post($endpoint, ['time' => '42:00', 'minutes' => 5])->assertSessionHasErrors('time');
        Http::assertNothingSent();

        $events = 'https://www.googleapis.com/calendar/v3/calendars/test-calendar/events';
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-access']),
            $events.'/*' => Http::sequence()->pushStatus(404)->push(['id' => 'existing']),
            $events => Http::response(['id' => 'created']),
        ]);

        $this->from(self::PAGE)->post($endpoint, $payload)->assertRedirect(self::PAGE)->assertSessionHas('success');
        $this->from(self::PAGE)->post($endpoint, ['time' => '11:00', 'minutes' => 10])->assertRedirect(self::PAGE)->assertSessionHas('success');

        $records = Http::recorded(fn (Request $request) => str_starts_with($request->url(), $events))->pluck(0)->values();
        $this->assertSame(['PATCH', 'POST', 'PATCH'], $records->map(fn (Request $request) => $request->method())->all());
        $this->assertSame($events.'/'.$records[1]['id'], $records[2]->url());
        $this->assertSame('QA test reminder', $records[1]['summary']);
        $this->assertSame('private', $records[1]['visibility']);
        $this->assertSame('2027-01-04T10:30:00+13:00', $records[1]['start']['dateTime']);
        $this->assertSame([['method' => 'popup', 'minutes' => 5]], $records[1]['reminders']['overrides']);
        $this->assertSame([['method' => 'popup', 'minutes' => 10]], $records[2]['reminders']['overrides']);
    }
}
