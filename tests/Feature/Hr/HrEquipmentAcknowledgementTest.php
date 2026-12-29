<?php

namespace Tests\Feature\Hr;

use App\Models\HrEmployee;
use App\Models\HrEquipmentIssuance;
use App\Models\User;
use App\Services\Hr\EquipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class HrEquipmentAcknowledgementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hr.enabled' => true, 'hr.notifications_enabled' => false]);
    }

    public function test_only_the_assigned_employee_can_sign_and_the_signed_pdf_keeps_the_original_custody_record(): void
    {
        [$admin, $employee, $asset, $record] = $this->issue();
        $url = $this->url($record);
        $payload = ['revision' => 1, 'method' => 'typed', 'name' => 'Taylor Avery Example', 'consent' => true];
        $this->actingAs($admin)->postJson($url.'/sign', $payload)->assertForbidden();
        $this->withSession(['user_view' => ['target_id' => $employee->user_id, 'token' => 'equipment-test']])
            ->postJson($url.'/sign', $payload, ['X-Luvep-User-View' => 'equipment-test'])->assertForbidden();
        $this->withSession(['user_view' => null]);
        $other = User::factory()->create(['role' => 'sales']);
        HrEmployee::create(['user_id' => $other->id, 'status' => 'active']);
        $this->actingAs($other)->get($url.'/pdf')->assertForbidden();
        $this->postJson($url.'/sign', $payload)->assertForbidden();
        $this->actingAs($employee->user)->get($url.'/pdf')->assertNotFound();
        $this->postJson($url.'/sign', [...$payload, 'consent' => false])->assertUnprocessable();
        $this->postJson($url.'/sign', $payload)->assertRedirect();

        $record->refresh();
        $this->assertSame('typed', $record->signature_method);
        $this->assertSame($employee->user_id, $record->signed_by);
        $this->assertStringNotContainsString('JVBERi0', $record->getRawOriginal('signed_pdf'));
        $pdf = $this->get($url.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $text = (new Parser)->parseContent($pdf)->getText();
        foreach (['Taylor Avery Example', 'TEST-HR-001', 'Working', 'USB charger', 'Typed full legal name', 'remains company property'] as $expected) {
            $this->assertStringContainsString($expected, preg_replace('/\s+/u', ' ', $text));
        }
        $this->postJson($url.'/sign', [...$payload, 'name' => 'Replacement name'])->assertRedirect();
        app(EquipmentService::class)->recordReturn($admin, $asset, 'Returned with scratches', $asset->version);
        $this->actingAs($admin)->get($url.'/pdf')->assertOk();
        $this->assertSame($pdf, $this->actingAs($employee->user)->get($url.'/pdf')->assertOk()->getContent());
        $this->assertSame('Taylor Avery Example', $record->fresh()->signed_name);
    }

    public function test_drawn_signature_rejects_blank_images_and_corrected_condition_requires_review_again(): void
    {
        [$admin, $employee, $asset, $record] = $this->issue();
        $url = $this->url($record);
        $image = imagecreatetruecolor(360, 110);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        $png = static function () use ($image): string {
            ob_start();
            imagepng($image);

            return 'data:image/png;base64,'.base64_encode(ob_get_clean());
        };
        $payload = ['revision' => 1, 'method' => 'drawn', 'consent' => true];
        $this->actingAs($employee->user)->postJson($url.'/sign', [...$payload, 'drawing' => $png()])->assertUnprocessable();
        imageline($image, 15, 15, 110, 75, imagecolorallocate($image, 20, 30, 40));
        $payload['drawing'] = $png();
        $this->postJson($url.'/concern', ['revision' => 1, 'reason' => 'Charger missing.'])->assertRedirect();
        $this->postJson($url.'/sign', $payload)->assertConflict();
        $this->actingAs($admin)->postJson($url.'/reopen', ['revision' => 1, 'condition' => 'Verified after correction', 'accessories' => 'Replacement charger'])->assertRedirect();
        $this->actingAs($employee->user)->postJson($url.'/sign', $payload)->assertConflict();
        $this->postJson($url.'/sign', [...$payload, 'revision' => 2])->assertRedirect();

        $pdf = $this->get($url.'/pdf')->assertOk()->getContent();
        $this->assertStringContainsString('/Subtype /Image', $pdf);
        $text = (new Parser)->parseContent($pdf)->getText();
        $this->assertStringContainsString('Drawn signature', $text);
        $this->assertStringContainsString('Replacement charger', $text);
        $this->assertSame('Verified after correction', $asset->fresh()->condition);
    }

    public function test_draft_files_become_available_only_to_the_employee_after_hr_issues_the_asset(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = HrEmployee::create(['user_id' => User::factory()->create(['role' => 'sales'])->id, 'status' => 'active']);
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        $attachment = UploadedFile::fake()->createWithContent('condition.png', $contents);
        $asset = app(EquipmentService::class)->issue($admin, $employee, 'DRAFT-001', 'Monitor', [
            'category' => 'Monitor', 'condition' => 'New',
        ], [$attachment], true);
        $draft = $asset->latestIssuance;
        $file = $draft->files()->sole();
        $url = $this->url($draft);
        $fileUrl = $url.'/files/'.$file->id;
        $this->assertSame('reserved', $asset->status);
        $this->assertSame('draft', $draft->status);
        $this->actingAs($employee->user)->get($fileUrl)->assertForbidden();
        $this->postJson($url.'/sign', ['revision' => 1, 'method' => 'typed', 'name' => 'Employee QA', 'consent' => true])->assertConflict();
        $this->actingAs($admin)->postJson($url.'/publish', ['revision' => 1])->assertRedirect();
        $this->assertSame('issued', $asset->fresh()->status);
        $this->assertSame('pending', $draft->fresh()->status);
        $this->assertSame($contents, $this->actingAs($employee->user)->get($fileUrl)->assertOk()->getContent());
    }

    private function issue(): array
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = HrEmployee::create(['user_id' => User::factory()->create(['role' => 'sales'])->id, 'status' => 'active', 'employee_number' => 'TEST-HR-E01']);
        $asset = app(EquipmentService::class)->issue($admin, $employee, 'TEST-HR-001', 'Test laptop', [
            'category' => 'Laptop', 'condition' => 'Working', 'details' => ['accessories' => 'USB charger'],
        ]);

        return [$admin, $employee, $asset, $asset->latestIssuance];
    }

    private function url(HrEquipmentIssuance $record): string
    {
        return 'https://hr.luvep.com/equipment/issuances/'.$record->id;
    }
}
