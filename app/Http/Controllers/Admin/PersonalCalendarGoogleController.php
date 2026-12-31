<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PersonalCalendarGoogleConnection;
use App\Models\PersonalCalendarTask;
use App\Services\PersonalTaskGoogleCalendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class PersonalCalendarGoogleController extends Controller
{
    private const SESSION_KEY = 'personal_calendar_google_oauth';

    public function connect(Request $request, PersonalTaskGoogleCalendar $google): RedirectResponse
    {
        $userId = $this->owner($request);
        abort_unless($google->configured(), 503);
        if (PersonalCalendarGoogleConnection::find($userId)) {
            return to_route('admin.personal-calendar.index');
        }

        $state = Str::random(64);
        $verifier = Str::random(64);
        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'verifier' => $verifier,
            'owner' => $userId,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->away($google->authorizeUrl($state, $verifier));
    }

    public function callback(Request $request, PersonalTaskGoogleCalendar $google): RedirectResponse
    {
        $userId = $this->owner($request);
        $pending = $request->session()->pull(self::SESSION_KEY);
        $state = $request->query('state');
        abort_unless($google->configured() && $pending && $pending['owner'] === $userId
            && $pending['expires_at'] >= now()->timestamp && is_string($state)
            && hash_equals($pending['state'], $state), 403);

        $code = $request->query('code');
        if ($request->query('error') || ! is_string($code) || $code === '') {
            return to_route('admin.personal-calendar.index')->with('error', 'Google Calendar connection cancelled.');
        }

        try {
            Cache::lock('personal-calendar-google-connect:'.$userId, 30)->block(2, function () use ($google, $userId, $code, $pending) {
                if (! PersonalCalendarGoogleConnection::find($userId)) {
                    $google->connect($userId, $code, $pending['verifier']);
                }
            });
        } catch (Throwable) {
            return to_route('admin.personal-calendar.index')->with('error', 'Could not connect Google Calendar. Try connecting again.');
        }

        return to_route('admin.personal-calendar.index')->with('success', 'Google Calendar connected.');
    }

    public function disconnect(Request $request, PersonalTaskGoogleCalendar $google): RedirectResponse
    {
        $connection = PersonalCalendarGoogleConnection::findOrFail($this->owner($request));
        try {
            $google->disconnect($connection);
        } catch (Throwable) {
            return back()->with('error', 'Could not disconnect Google Calendar. Try disconnecting again.');
        }

        return back()->with('success', 'Google Calendar disconnected.');
    }

    public function saveReminder(Request $request, int $id, PersonalTaskGoogleCalendar $google): RedirectResponse
    {
        $userId = $this->owner($request);
        $task = PersonalCalendarTask::where('user_id', $userId)->whereNull('completed_at')->findOrFail($id);
        $connection = PersonalCalendarGoogleConnection::findOrFail($userId);
        abort_unless($google->configured(), 503);

        $data = $request->validate([
            'time' => ['required', 'date_format:H:i'],
            'minutes' => ['required', 'integer', 'between:0,40320'],
        ]);

        try {
            $google->saveReminder($connection, $task, $data['time'], (int) $data['minutes']);
        } catch (Throwable) {
            return back()->with('error', 'Could not save the Google Calendar reminder. Check your connection and try again.');
        }

        return back()->with('success', 'Reminder saved in Google Calendar.');
    }

    private function owner(Request $request): int
    {
        abort_if($request->attributes->has('user_view_target') || $request->attributes->has('user_view_actor'), 403);

        return $request->user()->id;
    }
}
