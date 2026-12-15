<?php

namespace Tests\Feature\Immigration;

use App\Mail\TemplatedMessage;
use App\Models\EmailAutomationMessage;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\EmailAutomationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VisaOutcomeEmailLinkTest extends TestCase
{
    use RefreshDatabase;

    private function case(): Lead
    {
        return Lead::create([
            'first_name' => 'Test',
            'last_name' => 'Applicant',
            'email' => 'applicant@example.test',
            'is_immigration_case' => true,
        ]);
    }

    private function document(Lead $case, string $variant, string $status = LeadDocument::STATUS_STAFF_SHARED): LeadDocument
    {
        $document = $case->documents()->create([
            'source' => LeadDocument::SOURCE_UPLOAD,
            'source_variant' => $variant,
            'status' => $status,
            'original_name' => 'outcome.pdf',
            'file_path' => fake()->uuid().'.pdf',
            'mime' => 'application/pdf',
        ]);
        Storage::disk('local')->put($document->file_path, 'Example outcome document');

        return $document;
    }

    public function test_email_links_to_the_latest_shared_document_for_its_own_outcome(): void
    {
        Storage::fake('local');
        Mail::fake();
        $case = $this->case();
        $owner = User::factory()->create(['role' => 'lead', 'lead_id' => $case->id]);
        $this->document($case, 'outcome:approved_visa');
        $approval = $this->document($case, 'outcome:approved_visa');
        $this->document($case, 'outcome:approved_visa', LeadDocument::STATUS_APPROVED);
        $decline = $this->document($case, 'decline');

        foreach (['approved_visa' => $approval, 'decline_visa' => $decline] as $event => $document) {
            $eventKey = 'immigration.stage.'.$event;
            MessageTemplate::create([
                'key' => $event, 'department' => 'immigration', 'name' => $event,
                'channels' => ['email'], 'email_subject' => $event,
                'email_body' => '<a href="{{visa_outcome_url}}">View my visa outcome</a>',
                'is_active' => true,
            ]);
            EmailAutomationMessage::create([
                'event_key' => $eventKey, 'recipient' => 'client',
                'template_key' => $event, 'channel' => 'email', 'enabled' => true,
            ]);
            $this->assertTrue(app(EmailAutomationService::class)->fire($eventKey, $case));
            $url = route('portal.lead.documents.visa-outcome', ['docId' => $document->id]);
            Mail::assertQueued(TemplatedMessage::class, fn ($mail) => $mail->subjectLine === $event
                && str_contains($mail->markdownBody, 'href="'.$url.'"'));
        }

        $case->documents()->where('source_variant', 'outcome:approved_visa')->update(['status' => LeadDocument::STATUS_APPROVED]);
        $this->assertTrue(app(EmailAutomationService::class)->fire('immigration.stage.approved_visa', $case));
        $fallback = route('portal.lead.documents');
        Mail::assertQueued(TemplatedMessage::class, fn ($mail) => $mail->subjectLine === 'approved_visa'
            && str_contains($mail->markdownBody, 'href="'.$fallback.'"'));

        $owner->update(['is_active' => false]);
        $this->assertTrue(app(EmailAutomationService::class)->fire('immigration.stage.decline_visa', $case));
        Mail::assertQueued(TemplatedMessage::class, fn ($mail) => $mail->subjectLine === 'decline_visa'
            && str_contains($mail->markdownBody, 'href="'.$fallback.'"'));
    }

    public function test_link_requires_login_and_only_serves_the_owners_shared_outcome(): void
    {
        Storage::fake('local');
        $case = $this->case();
        $outcome = $this->document($case, 'decline');
        $otherDocument = $this->document($case, 'outcome:interim_visa_issued');
        $url = route('portal.lead.documents.visa-outcome', ['docId' => $outcome->id]);

        $this->get($url)->assertRedirect('/login')->assertSessionHas('url.intended', $url);
        $owner = User::factory()->create(['role' => 'lead', 'lead_id' => $case->id]);
        $this->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertRedirect($url);
        $this->get($url)->assertDownload('outcome.pdf');
        $this->get(route('portal.lead.documents.visa-outcome', ['docId' => $otherDocument->id]))->assertNotFound();
        $outcome->update(['status' => LeadDocument::STATUS_APPROVED]);
        $this->get($url)->assertNotFound();

        $outcome->update(['status' => LeadDocument::STATUS_STAFF_SHARED]);
        $other = User::factory()->create(['role' => 'lead', 'lead_id' => $this->case()->id]);
        $this->actingAs($other)->get($url)->assertNotFound();
    }
}
