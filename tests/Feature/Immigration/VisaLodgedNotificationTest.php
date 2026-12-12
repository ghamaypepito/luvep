<?php

namespace Tests\Feature\Immigration;

use App\Mail\TemplatedMessage;
use App\Models\EmailAutomationMessage;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Immigration\CaseStepService;
use Database\Seeders\CaseStepTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VisaLodgedNotificationTest extends TestCase
{
    use RefreshDatabase;

    public static function notificationChoices(): array
    {
        return [
            'legacy case: send' => [false, true, true],
            'legacy case: skip' => [false, false, false],
            'legacy caller: omitted choice' => [false, null, true],
            'chained case: send' => [true, true, true],
            'chained case: skip' => [true, false, false],
        ];
    }

    #[DataProvider('notificationChoices')]
    public function test_move_to_visa_lodged_respects_the_choice(bool $chained, ?bool $notify, bool $shouldSend): void
    {
        Mail::fake();
        $case = Lead::create([
            'first_name' => 'Synthetic', 'last_name' => 'Applicant', 'email' => 'lodged@example.test',
            'is_immigration_case' => true, 'immigration_stage' => 'Request to Lodge', 'inz_visa_type' => 'Student Visa',
        ]);
        if ($chained) {
            $this->seed(CaseStepTemplateSeeder::class);
            app(CaseStepService::class)->instantiate($case);
        }
        MessageTemplate::create([
            'key' => 'lodged_test', 'department' => 'immigration', 'name' => 'Lodgement notice', 'channels' => ['email'],
            'email_subject' => 'Visa application lodged', 'email_body' => 'Dear {{first_name}}, your application has been lodged.',
            'is_active' => true,
        ]);
        EmailAutomationMessage::create([
            'event_key' => 'immigration.stage.visa_lodged', 'recipient' => 'client',
            'template_key' => 'lodged_test', 'channel' => 'email', 'enabled' => true,
        ]);

        $path = "/portal/immigration/cases/{$case->id}/stage";
        $payload = [
            'immigration_stage' => 'Visa Lodged', 'stage_note' => 'Synthetic lodgement note',
            'effective_on' => '2026-12-01',
        ] + ($notify === null ? [] : ['notify' => $notify]);
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']))
            ->post($path, $payload)->assertRedirect()->assertSessionHasNoErrors();

        $case->refresh();
        $this->assertSame('Visa Lodged', $case->immigration_stage);
        $event = collect($case->stage_history)->last();
        $this->assertSame('2026-12-01', $event['effective_on']);
        $this->assertDatabaseHas('lead_notes', ['lead_id' => $case->id, 'body' => 'Stage → Visa Lodged: Synthetic lodgement note']);

        if ($shouldSend) {
            Mail::assertQueued(TemplatedMessage::class, fn ($mail) => $mail->hasTo($case->email)
                && $mail->subjectLine === 'Visa application lodged');
        }

        $this->post($path, $payload)->assertRedirect()->assertSessionHasNoErrors();
        Mail::assertQueuedCount($shouldSend ? 1 : 0);
    }
}
