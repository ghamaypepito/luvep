<?php

namespace Tests\Feature;

use App\Models\AffiliateApplication;
use App\Models\Lead;
use App\Models\Program;
use App\Models\User;
use App\Services\ArpOffshoreDocuments as Arp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class ArpOffshoreDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_arp_documents_render_and_issue_with_the_linked_company_contact(): void
    {
        Mail::fake();
        Storage::fake('local');
        $staff = User::factory()->create(['name' => 'QA Staff Reviewer', 'role' => 'admin', 'is_active' => true]);
        $company = User::factory()->create(['name' => Arp::COMPANY, 'role' => 'agent']);
        $application = AffiliateApplication::create([
            'uuid' => (string) Str::uuid(), 'name' => Arp::COMPANY, 'email' => $company->email,
            'applicant_type' => 'company', 'decision' => 'approved', 'user_id' => $company->id,
            'phone' => '+971 500 000 000', 'location' => 'Dubai', 'consented_at' => now(),
            'verified_at' => now(), 'submitted_at' => now(),
        ]);
        $application->forceFill([
            'representative_name' => 'Alan Palma', 'representative_email' => 'alan@example.test',
            'representative_phone' => '+971 500 000 000',
        ])->save();
        $program = Program::create(['title' => 'QA Offshore Programme', 'status' => 'published', 'category' => 'bachelors', 'level' => '7']);
        $lead = Lead::create(['first_name' => 'ARP QA', 'last_name' => 'Lead']);
        $this->actingAs($staff);
        $base = "/admin/leads/{$lead->id}";
        $bank = ['bank_routing_code' => '808610099'];
        $proposal = $bank + ['program_ids' => [$program->id]];
        $agreement = $bank + ['school_enrolment_fee' => 4321, 'currency' => 'nzd'];
        $this->get("{$base}/generate/consultancy_offshore/preview?school_enrolment_fee=4321")
            ->assertOk()->assertSee('NZ$ 4,321.00')->assertDontSee('AED 4,321.00');

        foreach ([Arp::PROPOSAL => $proposal, Arp::AGREEMENT => $agreement] as $type => $fields) {
            $preview = $this->get("{$base}/generate/{$type}/preview?".http_build_query($fields))
                ->assertOk()->assertSee('arp-offshore-logo.png')->assertSee(Arp::COMPANY)
                ->assertSee('Alan Palma')->assertSee('808610099')->assertDontSee('QA Staff Reviewer');
            $draft = $this->post("{$base}/generate/{$type}/download-preview", $fields)
                ->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertArpPdf($draft->getContent());
            if ($type === Arp::AGREEMENT) {
                $preview->assertSee('AED 4,321.00');
                $this->assertStringContainsString('AED 4,321.00', (new Parser)->parseContent($draft->getContent())->getText());
            }
        }

        $this->assertDatabaseCount('lead_documents', 0);
        $this->postJson("{$base}/generate/".Arp::AGREEMENT, $agreement)
            ->assertUnprocessable()->assertJsonValidationErrors('arp_confirmed');
        $this->postJson("{$base}/generate/".Arp::AGREEMENT, $agreement + [
            'arp_confirmed' => true, 'bank_name' => 'RCBC', 'bank_account_number' => 'wrong-preset',
        ])->assertUnprocessable()->assertJsonValidationErrors('arp_confirmed');
        $this->assertNull($lead->fresh()->consultancy_review);
        $this->post("{$base}/proposal", $proposal + ['arp_confirmed' => true, 'proposal_kind' => Arp::PROPOSAL])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post("{$base}/generate/".Arp::AGREEMENT, $agreement + ['arp_confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('aed', $lead->fresh()->consultancy_review['currency']);

        foreach (['program-verification', 'consultancy-verification'] as $verification) {
            $this->post("/{$verification}/{$lead->id}/approve", ['verify_all' => true, 'send_email' => false])
                ->assertRedirect()->assertSessionHasNoErrors();
        }

        $documents = $lead->documents()->get();
        $this->assertEqualsCanonicalizing([Arp::PROPOSAL, 'consultancy:offshore_arp:single'], $documents->pluck('source_variant')->all());
        foreach ($documents as $document) {
            $binary = Storage::disk('local')->get($document->file_path);
            $this->assertArpPdf($binary);
            if ($document->source_variant === 'consultancy:offshore_arp:single') {
                $this->assertStringContainsString('AED 4,321.00', (new Parser)->parseContent($binary)->getText());
            }
        }
        Mail::assertNothingOutgoing();
    }

    public function test_missing_company_contact_does_not_allow_arp_document_submission(): void
    {
        $lead = Lead::create(['first_name' => 'Missing', 'last_name' => 'Representative']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson("/admin/leads/{$lead->id}/generate/".Arp::AGREEMENT, [
                'school_enrolment_fee' => 0, 'arp_confirmed' => true,
            ])->assertUnprocessable()->assertJsonValidationErrors('arp_contact');
        $this->assertDatabaseCount('lead_documents', 0);
    }

    private function assertArpPdf(string $binary): void
    {
        $text = (new Parser)->parseContent($binary)->getText();
        $this->assertMatchesRegularExpression('/Account number:\s*'.Arp::BANK['bank_account_number'].'/', $text);
        foreach ([Arp::COMPANY, 'Alan Palma', '808610099', 'AED'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringNotContainsString('ePathways', $text);
        $this->assertStringNotContainsString('QA Staff Reviewer', $text);
    }
}
