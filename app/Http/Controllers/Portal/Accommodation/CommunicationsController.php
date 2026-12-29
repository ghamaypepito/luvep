<?php

namespace App\Http\Controllers\Portal\Accommodation;

use App\Http\Controllers\Controller;
use App\Models\AccommodationEmailMessage;
use App\Services\Accommodation\{RecordCommunications, ViewingSchedule};
use App\Services\CommunicationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CommunicationsController extends Controller
{
    public function show(Request $request, string $kind, int $record, RecordCommunications $communications)
    {
        $this->authorizeStaff($request);
        $source = $communications->record($kind, $record);
        abort_unless($source, 404);

        return inertia('portal/accommodation/Communications', [
            'record' => [
                'name' => $source->display_name ?: ($source->full_legal_name ?: ($source->full_name ?: ($source->name ?: $source->email))),
                'email' => $source->email,
                'send_url' => route('portal.accommodation.communications.send', [$kind, $record], false),
                'back_url' => match ($kind) {
                    'tenant' => route('portal.accommodation.tenants.show', $record, false),
                    'enquiry' => route('portal.accommodation.applications.show', $record, false),
                    'home-enquiry' => route('portal.accommodation.leads.home-enquiry', $record, false),
                    default => route('portal.accommodation.viewings', absolute: false),
                },
            ],
            'messages' => AccommodationEmailMessage::where('record_type', $kind)->where('record_id', $record)
                ->whereNotNull('occurred_at')->latest('occurred_at')->latest('id')
                ->paginate(30, ['id', 'direction', 'address', 'subject', 'body', 'occurred_at']),
        ]);
    }

    public function review(Request $request)
    {
        $this->authorizeStaff($request);

        return inertia('portal/accommodation/Communications', [
            'record' => null,
            'kinds' => array_keys(RecordCommunications::TYPES),
            'messages' => AccommodationEmailMessage::where('direction', 'in')->whereNull('record_id')
                ->latest('occurred_at')->latest('id')->paginate(30, ['id', 'direction', 'address', 'subject', 'body', 'occurred_at', 'review_reason']),
        ]);
    }

    public function assign(Request $request, int $reply, RecordCommunications $communications)
    {
        $this->authorizeStaff($request);
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(RecordCommunications::TYPES))], 'record_id' => 'required|integer|min:1']);
        $communications->assign($reply, $data['kind'], $data['record_id'], $request->user());

        return back()->with('success', 'Reply linked to the verified Accommodation record.');
    }

    public function send(Request $request, string $kind, int $record, RecordCommunications $communications, CommunicationService $mail)
    {
        $this->authorizeStaff($request);
        $source = $communications->record($kind, $record);
        abort_unless($source, 404);
        $data = $request->validate(['recipient' => 'required|email:rfc|max:255', 'subject' => 'required|string|max:255', 'body' => 'required|string|max:12000']);
        if (strcasecmp(trim((string) $source->email), $data['recipient']) !== 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['recipient' => 'The record email changed. Reopen Communications before sending.']);
        }
        $log = $mail->sendComposedEmail($data['recipient'], $data['subject'], nl2br(e($data['body'])), rawHtml: true,
            accommodation: ['communications_record' => ['type' => $kind, 'id' => $record]]);
        if ($log->status === \App\Models\MessageLog::STATUS_FAILED) {
            throw \Illuminate\Validation\ValidationException::withMessages(['body' => 'The email could not be queued.']);
        }

        return back()->with('success', 'Email queued.');
    }

    private function authorizeStaff(Request $request): void
    {
        abort_unless($request->user() && ViewingSchedule::staffCanManage($request->user())
            && ! $request->attributes->get('user_view_actor'), 403);
    }
}
