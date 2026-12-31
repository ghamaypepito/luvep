<?php

namespace App\Services;

use App\Models\PersonalCalendarGoogleConnection;
use App\Models\PersonalCalendarTask;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PersonalTaskGoogleCalendar
{
    public const SCOPE = 'https://www.googleapis.com/auth/calendar.app.created';

    public function configured(): bool
    {
        return filled(config('services.personal_calendar_google.client_id'))
            && filled(config('services.personal_calendar_google.client_secret'));
    }

    public function authorizeUrl(string $state, string $verifier): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('services.personal_calendar_google.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'access_type' => 'offline',
            'prompt' => 'consent select_account',
            'state' => $state,
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(int $userId, string $code, string $verifier): void
    {
        $token = $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $this->redirectUri(),
        ]);
        if (empty($token['refresh_token']) || ! in_array(self::SCOPE, explode(' ', $token['scope'] ?? ''), true)) {
            throw new RuntimeException('Google Calendar consent was incomplete.');
        }

        $calendar = $this->client($token['access_token'])->post('calendars', [
            'summary' => 'Luvep My Task Calendar',
            'timeZone' => PersonalCalendarTask::TIMEZONE,
        ])->throw()->json('id');
        if (! is_string($calendar) || $calendar === '') {
            throw new RuntimeException('Google Calendar did not return a calendar identifier.');
        }

        PersonalCalendarGoogleConnection::create([
            'user_id' => $userId,
            'calendar_id' => $calendar,
            'refresh_token' => $token['refresh_token'],
        ]);
    }

    public function disconnect(PersonalCalendarGoogleConnection $connection): void
    {
        $result = Http::asForm()->timeout(8)->post('https://oauth2.googleapis.com/revoke', [
            'token' => $connection->refresh_token,
        ]);
        if (! $result->successful() && $result->json('error') !== 'invalid_token') {
            throw new RuntimeException('Google did not confirm revocation.');
        }
        $connection->delete();
    }

    public function saveReminder(PersonalCalendarGoogleConnection $connection, PersonalCalendarTask $task, string $time, int $minutes): void
    {
        $start = CarbonImmutable::parse($task->due_on.' '.$time, PersonalCalendarTask::TIMEZONE);
        $id = 'luveptask'.hash('sha256', config('app.url').'/'.$task->id);
        $event = [
            'summary' => $task->title,
            'start' => ['dateTime' => $start->toIso8601String(), 'timeZone' => PersonalCalendarTask::TIMEZONE],
            'end' => ['dateTime' => $start->addMinutes(15)->toIso8601String(), 'timeZone' => PersonalCalendarTask::TIMEZONE],
            'visibility' => 'private',
            'transparency' => 'transparent',
            'reminders' => ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => $minutes]]],
        ];

        $token = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $connection->refresh_token]);
        $client = $this->client($token['access_token']);
        $events = 'calendars/'.rawurlencode($connection->calendar_id).'/events';
        $updated = $client->patch($events.'/'.$id, $event);
        if ($updated->status() !== 404 && $updated->status() !== 410) {
            $updated->throw();
            return;
        }

        $created = $client->post($events, ['id' => $id, ...$event]);
        if ($created->status() === 409) {
            $client->patch($events.'/'.$id, $event)->throw();
            return;
        }
        $created->throw();
    }

    private function redirectUri(): string
    {
        return rtrim(config('app.url'), '/').route('admin.personal-calendar.google.callback', [], false);
    }

    private function token(array $parameters): array
    {
        $token = Http::asForm()->timeout(8)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('services.personal_calendar_google.client_id'),
            'client_secret' => config('services.personal_calendar_google.client_secret'),
            ...$parameters,
        ])->throw()->json();
        if (empty($token['access_token'])) {
            throw new RuntimeException('Google did not return an access token.');
        }
        return $token;
    }

    private function client(string $token): PendingRequest
    {
        return Http::baseUrl('https://www.googleapis.com/calendar/v3')->withToken($token)->acceptJson()->timeout(8);
    }
}
