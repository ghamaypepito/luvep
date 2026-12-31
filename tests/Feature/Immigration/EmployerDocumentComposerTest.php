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

    public function test_employer_directory_record_can_be_used_without_a_job_check(): void
    {
        $this->withoutVite();
        config(['mail.default' => 'array']);
        Storage::fake('employer_private');
        $mail = Mail::mailer('array')->getSymfonyTransport();
        $manager = User::factory()->create(['role' => 'immigration_manager']);
        $unassigned = User::factory()->create(['role' => 'immigration']);
        $adviser = User::factory()->create([
            'role' => 'immigration_adviser', 'iaa_licence_number' => '123456', 'iaa_licence_expiry' => now()->addYear(),
        ]);
        $company = ImmigrationEmployer::create([
            'legal_name' => 'Directory Employer Limited', 'employer_identifier' => 'DIRECT-TEST', 'stage' => 'approved_job_check',
        ]);
        $recipient = $company->portalAccount()->create([
            'name' => 'Test recipient', 'email' => 'directory-employer@example.test', 'role' => User::ROLE_EMPLOYER, 'password' => 'fixture-password',
        ]);
        $archived = ImmigrationEmployer::create(['legal_name' => 'Directory Employer Archived', 'employer_identifier' => 'DIRECT-ARCHIVED']);
        $archived->forceFill(['archived_at' => now()])->save();
        $workspace = '/portal/immigration/employers';
        $key = 'employer-'.$company->id;

        $this->actingAs($unassigned)->getJson("$workspace/composer/invoice/jobs?search=Directory")->assertExactJson([]);
        $this->getJson("$workspace/composer/engagement/$key")->assertNotFound();
        $this->actingAs($manager)->getJson("$workspace/composer/invoice/employer-".$archived->id)->assertNotFound();

        $settings = ['issued_date' => '2026-12-09', 'due_date' => '2026-12-16', 'include_gst' => true];
        foreach ([
            'engagement' => ['adviser_id' => $adviser->id, 'professional_fee' => '500', 'inz_fee' => '0', 'advertising_fee' => '0', 'with_invoice' => false],
            'invoice' => ['items' => [['description' => 'Employer professional fee', 'quantity' => 1, 'unit_price' => '100', 'taxable' => true]]],
        ] as $kind => $fields) {
            $before = $mail->messages()->count();
            $this->getJson("$workspace/composer/$kind/jobs?search=Directory")->assertExactJson([
                ['id' => $key, 'employer' => ['id' => $company->id, 'legal_name' => $company->legal_name]],
            ]);
            $url = "$workspace/composer/$kind/$key";
            $document = $kind === 'engagement' ? 'agreement' : 'invoice';
            $this->postJson("$url/preview", $fields + $settings + ['document' => $document])->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $revision = $this->putJson($url, $fields + $settings)->assertOk()->json('revision');
            $this->getJson($url)->assertJsonPath('draft.revision', $revision);
            $this->get("$workspace/documents/$kind")->assertInertia(fn (Assert $page) => $page
                ->where('drafts.data.0.employer.id', $company->id)->where('drafts.data.0.job_check', null));
            $review = $this->getJson("$url/review?revision=$revision")->assertOk()->assertJsonPath('recipient', $recipient->email);
            $this->assertCount($before, $mail->messages());
            $this->postJson("$url/send", ['token' => $review->json('token')])->assertOk();
            $this->assertCount($before + 1, $mail->messages());
            $message = $mail->messages()->last()->getOriginalMessage();
            $this->assertStringStartsWith('Employer '.$kind.' - ', $message->getSubject());
            $this->assertCount(1, $message->getAttachments());
            $this->assertStringStartsWith('%PDF-', $message->getAttachments()[0]->getBody());
        }

        $this->assertSame(0, $company->jobChecks()->count());
        $pack = $company->engagements()->sole();
        $invoice = $company->documentDrafts()->where('kind', 'invoice')->sole();
        $this->assertDatabaseHas('immigration_employer_documents', ['employer_id' => $company->id, 'job_check_id' => null, 'category' => 'engagement']);
        $this->actingAs($unassigned)->get("$workspace/files/".$pack->agreement_document_id)->assertNotFound();
        $outsider = $archived->portalAccount()->create([
            'name' => 'Other recipient', 'email' => 'direct-other@example.test', 'role' => User::ROLE_EMPLOYER, 'password' => 'fixture-password',
        ]);
        $agreementPath = '/portal/employer/engagements/'.$pack->id.'/agreement';
        $invoicePath = '/portal/employer/invoices/'.$invoice->id;
        $this->actingAs($outsider)->get($agreementPath)->assertNotFound();
        $this->get($invoicePath)->assertNotFound();
        $this->actingAs($recipient)->get($agreementPath)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($invoicePath)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/portal/employer/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('employerEngagement.id', $pack->id)->where('employerInvoice.id', $invoice->id)->has('jobChecks.data', 0));
    }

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
        $this->actingAs($staff)->getJson("$workspace/composer/engagement/jobs?search=Composer")->assertJsonPath('0.id', 'employer-'.$employer->id)->assertJsonPath('1.id', $job->id);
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
            ->assertJsonPath('totals.total_cents', 56000)
            ->assertJsonPath('documents.0.label', 'Invoice')
            ->assertJsonPath('number_pending', false);
        $invoicePreview = $invoiceReview->json('documents.0.url');
        $this->assertStringContainsString('Your Job Check invoice EINV-', $invoiceReview->json('html'));
        $this->get($invoicePreview)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($other)->getJson($invoicePreview)->assertNotFound();
        $this->actingAs($staff)->getJson("$invoice/review/documents/invoice?revision=$agreementRevision")
            ->assertUnprocessable()->assertJsonValidationErrors('draft');
        $this->assertSame(0, ImmigrationEmployerDocument::count());
        $this->assertCount(0, $mail->messages());
        $recipient->update(['email' => 'changed-composer@example.test']);
        $this->postJson("$invoice/send", ['token' => $invoiceReview->json('token')])->assertUnprocessable();
        $this->assertSame(0, ImmigrationEmployerDocument::count());
        $recipient->update(['email' => 'composer@example.test']);
        $this->postJson("$invoice/send", ['token' => $invoiceReview->json('token')])->assertOk();
        $this->postJson("$invoice/send", ['token' => $invoiceReview->json('token')])->assertOk();
        $this->assertCount(1, $mail->messages());
        $this->assertSame(0, $job->engagements()->count());

        $agreementReview = $this->getJson("$agreement/review?revision=$agreementRevision")->assertOk();
        $agreementReview->assertJsonPath('attachments', ['Letter of Engagement'])
            ->assertJsonPath('documents.0.label', 'Letter of Engagement')->assertJsonPath('number_pending', true);
        $this->assertStringContainsString('Please sign in', $agreementReview->json('html'));
        $this->get($agreementReview->json('documents.0.url'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson("$agreement/review/documents/invoice?revision=$agreementRevision")->assertNotFound();
        $this->assertCount(1, $mail->messages());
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
