<?php

namespace Tests\Feature\Immigration;

use App\Models\ImmigrationEmployer;
use App\Models\ImmigrationEmployerDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmployerDocumentComposerTest extends TestCase
{
    use RefreshDatabase;

    public function test_employer_composers_save_independent_drafts_and_only_send_reviewed_documents(): void
    {
        $this->withoutVite();
        config(['mail.default' => 'array']);
        $disk = Storage::fake('employer_private');
        $mail = Mail::mailer('array')->getSymfonyTransport();
        $staff = User::factory()->create(['role' => 'immigration']);
        $other = User::factory()->create(['role' => 'immigration']);
        $adviser = User::factory()->create([
            'role' => 'immigration_adviser', 'iaa_licence_number' => '123456', 'iaa_licence_expiry' => now()->addYear(),
        ]);
        $employer = ImmigrationEmployer::create(['legal_name' => 'Composer Test Employer', 'employer_identifier' => 'TEST-COMP']);
        $recipient = $employer->portalAccount()->create([
            'name' => 'Test recipient', 'email' => 'composer@example.test', 'role' => User::ROLE_EMPLOYER, 'password' => 'fixture-password',
        ]);
        $job = $employer->jobChecks()->create([
            'role_title' => 'Test Job Check', 'assigned_to' => $staff->id, 'stage' => 'intake', 'details' => [],
        ]);
        $workspace = '/portal/immigration/employers';
        $agreement = "$workspace/composer/engagement/".$job->id;
        $invoice = "$workspace/composer/invoice/".$job->id;
        $dates = ['issued_date' => '2026-12-09', 'due_date' => '2026-12-16', 'include_gst' => true];
        $agreementSettings = $dates + [
            'adviser_id' => $adviser->id, 'with_invoice' => false, 'professional_fee' => '500.00',
            'inz_fee' => '0', 'advertising_fee' => '0',
        ];
        $invoiceSettings = $dates + ['items' => [
            ['description' => 'Job Check professional fee', 'quantity' => 2, 'unit_price' => '200.00', 'taxable' => true],
            ['description' => 'Disbursement', 'quantity' => 1, 'unit_price' => '100.00', 'taxable' => false],
        ]];

        $this->actingAs($other)->getJson("$workspace/composer/engagement/jobs?search=Composer")->assertExactJson([]);
        $this->putJson($invoice, $invoiceSettings)->assertNotFound();
        $this->actingAs($staff)->getJson("$workspace/composer/engagement/jobs?search=Composer")->assertJsonPath('0.id', $job->id);
        $this->postJson("$agreement/preview", $agreementSettings + ['document' => 'agreement'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson("$invoice/preview", $invoiceSettings + ['document' => 'invoice'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(0, $job->documentDrafts()->count());

        $agreementRevision = $this->putJson($agreement, $agreementSettings)->assertOk()->json('revision');
        $invoiceRevision = $this->putJson($invoice, $invoiceSettings)->assertOk()->json('revision');
        $this->putJson($invoice, $invoiceSettings)->assertUnprocessable()->assertJsonValidationErrors('draft');
        $this->getJson($agreement)->assertJsonPath('draft.settings.professional_fee', '500.00');
        $this->getJson($invoice)->assertJsonPath('draft.settings.items.0.quantity', 2);
        $this->get("$workspace/documents/invoice")->assertInertia(fn (Assert $page) => $page
            ->where('drafts.data.0.job_check.id', $job->id)->missing('drafts.data.0.snapshot'));

        $this->postJson("$invoice/send", ['token' => str_repeat('a', 64)])->assertUnprocessable();
        $this->assertSame(0, ImmigrationEmployerDocument::count());
        $this->assertCount(0, $mail->messages());

        $invoiceReview = $this->getJson("$invoice/review?revision=$invoiceRevision")->assertOk();
        $invoiceReview->assertJsonPath('recipient', 'composer@example.test')->assertJsonPath('attachments', ['Invoice'])
            ->assertJsonPath('totals.total_cents', 56000);
        $recipient->update(['email' => 'changed-composer@example.test']);
        $this->postJson("$invoice/send", ['token' => $invoiceReview->json('token')])->assertUnprocessable();
        $this->assertSame(0, ImmigrationEmployerDocument::count());
        $recipient->update(['email' => 'composer@example.test']);
        $this->postJson("$invoice/send", ['token' => $invoiceReview->json('token')])->assertOk();
        $this->postJson("$invoice/send", ['token' => $invoiceReview->json('token')])->assertOk();
        $this->assertCount(1, $mail->messages());
        $this->assertSame(0, $job->engagements()->count());

        $agreementReview = $this->getJson("$agreement/review?revision=$agreementRevision")->assertOk();
        $agreementReview->assertJsonPath('attachments', ['Letter of Engagement']);
        $this->postJson("$agreement/send", ['token' => $agreementReview->json('token')])->assertOk();
        $this->assertCount(2, $mail->messages());
        $pack = $job->engagements()->sole();
        $this->assertNull($pack->invoice_document_id);
        $invoiceDraft = $job->documentDrafts()->where('kind', 'invoice')->sole();
        foreach ([$invoiceDraft->invoice_document_id, $pack->agreement_document_id] as $index => $id) {
            $message = $mail->messages()[$index]->getOriginalMessage();
            $this->assertSame($recipient->email, $message->getTo()[0]->getAddress());
            $this->assertCount(1, $message->getAttachments());
            $file = ImmigrationEmployerDocument::findOrFail($id);
            $this->assertSame($file->original_name, $message->getAttachments()[0]->getFilename());
            $this->assertSame($disk->get($file->storage_path), $message->getAttachments()[0]->getBody());
        }

        $path = '/portal/employer/invoices/'.$invoiceDraft->id;
        $outsider = User::factory()->create(['role' => User::ROLE_EMPLOYER, 'immigration_employer_id' =>
            ImmigrationEmployer::create(['legal_name' => 'Other test employer', 'employer_identifier' => 'TEST-OUT'])->id]);
        $this->actingAs($outsider)->get($path)->assertNotFound();
        $this->actingAs($recipient)->get($path)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/portal/employer/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('jobChecks.data.0.standalone_invoice.number', $invoiceDraft->invoiceNumber()));
    }
}
