<?php

namespace Tests\Feature\Immigration;

use App\Models\ActivityLog;
use App\Models\ImmigrationEmployer;
use App\Models\ImmigrationEmployerDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Tests\TestCase;

class EmployerEngagementDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_issue_sample_priced_documents_and_only_the_employer_can_review_and_sign(): void
    {
        $this->withoutVite();
        config(['mail.default' => 'array']);
        $disk = Storage::fake('employer_private');
        $staff = User::factory()->create(['role' => 'immigration']);
        $otherStaff = User::factory()->create(['role' => 'immigration']);
        $adviser = User::factory()->create([
            'name' => 'Sample Adviser', 'role' => 'immigration_adviser',
            'iaa_licence_number' => '123456', 'iaa_licence_expiry' => now()->addYear(),
        ]);
        $lapsed = User::factory()->create([
            'role' => 'immigration_adviser', 'iaa_licence_number' => '654321', 'iaa_licence_expiry' => now()->subDay(),
        ]);
        $company = ImmigrationEmployer::create(['legal_name' => 'Sample Employer Limited', 'employer_identifier' => 'TEST-ENG']);
        $client = $this->employerUser($company);
        $outsider = $this->employerUser(ImmigrationEmployer::create(['legal_name' => 'Other Business', 'employer_identifier' => 'TEST-OTHER']));
        $job = $company->jobChecks()->create([
            'role_title' => 'Butcher', 'stage' => 'intake', 'assigned_to' => $staff->id, 'details' => [],
            'engagement_pricing' => ['professional_fee_cents' => 80000, 'inz_fee_cents' => 73500, 'advertising_fee_cents' => 18000, 'include_gst' => true],
        ]);
        $jobPath = '/portal/immigration/employer-job-checks/'.$job->id;
        $issue = $jobPath.'/engagement';
        $settings = ['adviser_id' => $adviser->id, 'issued_date' => '2026-11-05', 'due_date' => '2026-11-11'];

        $this->actingAs($otherStaff)->post($issue, $settings)->assertNotFound();
        $this->actingAs($staff)->post($issue, ['adviser_id' => $lapsed->id] + $settings)->assertSessionHasErrors('adviser_id');
        $this->get($issue.'/preview/invoice?'.http_build_query($settings))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(0, $job->engagements()->count());
        $this->post($issue, $settings)->assertSessionHasNoErrors();
        $this->post($issue, $settings)->assertSessionHasNoErrors();
        $this->post($issue, ['due_date' => '2026-11-12'] + $settings)->assertSessionHasErrors('engagement');
        $pack = $job->engagements()->sole();
        $this->assertSame(183500, $pack->snapshot['totals']['total_cents']);
        $this->assertSame(12000, $pack->snapshot['totals']['gst_cents']);
        $this->assertSame('sent', $job->fresh()->details['engagement_status']);
        $this->assertSame(2, ImmigrationEmployerDocument::count());
        $this->patch($jobPath.'/engagement-pricing', [
            'professional_fee' => '999', 'inz_fee' => '735', 'advertising_fee' => '180', 'include_gst' => true,
        ])->assertSessionHasErrors('include_gst');

        $agreementPath = ImmigrationEmployerDocument::findOrFail($pack->agreement_document_id)->storage_path;
        $agreement = $disk->get($agreementPath);
        $invoice = $disk->get(ImmigrationEmployerDocument::findOrFail($pack->invoice_document_id)->storage_path);
        $this->assertStringStartsWith('%PDF-', $invoice);
        $this->assertSame(1, (new Fpdi)->setSourceFile(StreamReader::createByString($invoice)));
        $this->assertSame(hash('sha256', $agreement), $pack->agreement_sha256);
        $this->actingAs($otherStaff)->post($issue.'/email')->assertNotFound();
        $this->actingAs($staff)->post($issue.'/email')->assertSessionHasNoErrors();
        $email = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame($client->email, $email->getTo()[0]->getAddress());
        [$letterAttachment, $invoiceAttachment] = $email->getAttachments();
        $this->assertSame($agreement, $letterAttachment->getBody());
        $this->assertSame($invoice, $invoiceAttachment->getBody());
        $path = '/portal/employer/engagements/'.$pack->id;
        $signature = [
            'signer_name' => 'Sample Director', 'signer_title' => 'Director',
            'signature_data' => $this->signature(), 'terms_accepted' => 1,
        ];
        $this->actingAs($outsider)->get($path.'/agreement')->assertNotFound();
        $this->get($path.'/invoice')->assertNotFound();
        $this->post($path.'/sign', $signature)->assertNotFound();

        $this->actingAs($client)->get('/portal/employer/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('jobChecks.data.0.engagement.invoice_number', $pack->invoiceNumber())
            ->missing('jobChecks.data.0.engagement.snapshot'));
        $this->get($path.'/invoice')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->post($path.'/sign', $signature)->assertSessionHasErrors('engagement');
        $this->get($path.'/agreement')->assertOk();
        $this->post($path.'/sign', ['terms_accepted' => 0] + $signature)->assertSessionHasErrors('terms_accepted');
        $this->post($path.'/sign', ['signature_data' => 'bad-image'] + $signature)->assertSessionHasErrors('signature_data');
        $disk->put($agreementPath, $invoice);
        $this->post($path.'/sign', $signature)->assertSessionHasErrors('engagement');
        $disk->put($agreementPath, $agreement);
        $this->post($path.'/sign', $signature)->assertSessionHasNoErrors();
        $this->post($path.'/sign', $signature)->assertSessionHasErrors('engagement');
        $this->assertSame('signed', $job->fresh()->details['engagement_status']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'immigration_employer.engagement_signed', 'user_id' => $client->id]);

        $pack->refresh();
        $signed = $disk->get(ImmigrationEmployerDocument::findOrFail($pack->signed_document_id)->storage_path);
        $pdf = new Fpdi;
        $this->assertSame($pdf->setSourceFile(StreamReader::createByString($agreement)) + 1, $pdf->setSourceFile(StreamReader::createByString($signed)));
        $this->get($path.'/signed')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($agreement, $disk->get($agreementPath));
        $this->actingAs($staff)->post($issue.'/email')->assertSessionHasNoErrors();
        $signedEmail = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertSame($signed, $signedEmail->getAttachments()[0]->getBody());
        $this->assertStringContainsString('download your signed agreement', $signedEmail->getHtmlBody());
        $this->assertSame(3, ImmigrationEmployerDocument::count());
        $this->assertSame(1, ActivityLog::where('action', 'immigration_employer.engagement_issued')->count());
    }

    private function employerUser(ImmigrationEmployer $company): User
    {
        return $company->portalAccount()->create([
            'name' => 'Employer Contact', 'email' => strtolower($company->employer_identifier).'@example.test',
            'role' => User::ROLE_EMPLOYER, 'password' => 'Fixture-password-1234',
        ]);
    }

    private function signature(): string
    {
        $image = imagecreatetruecolor(240, 70);
        $white = imagecolorallocate($image, 255, 255, 255);
        $ink = imagecolorallocate($image, 22, 37, 52);
        imagefill($image, 0, 0, $white);
        imagestring($image, 5, 10, 30, 'Sample Director', $ink);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }
}
