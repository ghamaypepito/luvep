<?php

namespace Tests\Feature;

use App\Mail\TemplatedMessage;
use App\Models\EmailBranding;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessageTemplateBrandingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_store_accepts_optional_banner_and_footer_images(): void
    {
        Storage::fake('public');

        $this->actingAs($this->admin())
            ->from('/admin/message-templates')
            ->post('/admin/message-templates', [
                'key' => 'welcome_branded',
                'name' => 'Welcome (branded)',
                'department' => '',
                'channels' => ['email'],
                'email_subject' => 'Welcome {{first_name}}',
                'email_body' => '# Hi {{first_name}}',
                'is_active' => true,
                'banner_image' => UploadedFile::fake()->image('banner.png', 600, 200),
                'footer_image' => UploadedFile::fake()->image('footer.png', 520, 300),
            ])->assertRedirect();

        $template = MessageTemplate::where('key', 'welcome_branded')->first();
        $this->assertNotNull($template);
        $this->assertNotNull($template->banner_image);
        $this->assertNotNull($template->footer_image);
        Storage::disk('public')->assertExists($template->banner_image);
        Storage::disk('public')->assertExists($template->footer_image);
    }

    public function test_rich_html_body_is_stored_and_script_is_stripped(): void
    {
        $this->actingAs($this->admin())
            ->from('/admin/message-templates')
            ->post('/admin/message-templates', [
                'key' => 'rich_body',
                'name' => 'Rich body',
                'department' => '',
                'channels' => ['email'],
                'email_subject' => 'Hi',
                'email_body' => '<p style="text-align:center">Hello <strong>there</strong></p><script>alert(1)</script>',
                'is_active' => true,
            ])->assertRedirect();

        $body = MessageTemplate::where('key', 'rich_body')->value('email_body');
        $this->assertStringContainsString('<strong>there</strong>', $body);
        $this->assertStringContainsString('text-align:center', $body);
        $this->assertStringNotContainsString('<script', $body);
    }

    public function test_images_are_optional(): void
    {
        Storage::fake('public');

        $this->actingAs($this->admin())
            ->from('/admin/message-templates')
            ->post('/admin/message-templates', [
                'key' => 'plain_template',
                'name' => 'Plain',
                'department' => '',
                'channels' => ['email'],
                'email_subject' => 'Hi',
                'email_body' => 'Body',
                'is_active' => true,
            ])->assertRedirect();

        $template = MessageTemplate::where('key', 'plain_template')->first();
        $this->assertNull($template->banner_image);
        $this->assertNull($template->footer_image);
    }

    public function test_no_branding_can_be_saved_and_is_applied_to_a_test_email(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());
        $this->post('/admin/message-templates', [
            'key' => 'no_branding_test',
            'name' => 'Plain template',
            'department' => 'education',
            'channels' => ['email'],
            'email_subject' => 'Welcome',
            'email_body' => 'Plain body retained.',
            'branding' => EmailBranding::NONE,
            'is_active' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $template = MessageTemplate::where('key', 'no_branding_test')->sole();
        $this->get("/admin/message-templates/{$template->id}")
            ->assertOk()->assertInertia(fn ($page) => $page
                ->where('template.branding', EmailBranding::NONE)
                ->where('brandingOptions', fn ($options) => collect($options)->contains([
                    'value' => EmailBranding::NONE, 'label' => 'No branding', 'banner_url' => null, 'footer_url' => null,
                ])));
        $this->post("/admin/message-templates/{$template->id}/test", ['email' => 'branding-test@example.com'])
            ->assertRedirect()->assertSessionHas('success');
        Mail::assertQueued(TemplatedMessage::class, function (TemplatedMessage $mail) {
            $this->assertSame(EmailBranding::NONE, $mail->branding);
            $html = $mail->render();
            $this->assertStringContainsString('Plain body retained.', $html);
            $this->assertStringNotContainsString('alt="EP" width="600"', $html);
            $this->assertStringNotContainsString('Book your free consultation with EP', $html);

            return $mail->hasTo('branding-test@example.com');
        });
    }

    public function test_no_branding_keeps_an_explicit_banner_upload(): void
    {
        Storage::fake('public');
        $path = UploadedFile::fake()->image('custom.png')->store('templates/banners', 'public');
        $html = (new TemplatedMessage('Subject', 'Body', [], bannerImage: $path, branding: EmailBranding::NONE))->render();

        $this->assertStringContainsString(Storage::disk('public')->url($path), $html);
        $this->assertStringNotContainsString('Book your free consultation with EP', $html);
    }

    public function test_remove_flag_clears_saved_banner(): void
    {
        Storage::fake('public');
        $path = UploadedFile::fake()->image('b.png')->store('templates/banners', 'public');
        $template = MessageTemplate::create([
            'key' => 'has_banner', 'name' => 'Has banner', 'department' => '',
            'channels' => ['email'], 'email_subject' => 'x', 'email_body' => 'y',
            'banner_image' => $path, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())
            ->from("/admin/message-templates/{$template->id}")
            ->put("/admin/message-templates/{$template->id}", [
                'name' => 'Has banner', 'channels' => ['email'],
                'email_subject' => 'x', 'email_body' => 'y', 'is_active' => true,
                'remove_banner' => true,
            ])->assertRedirect();

        $this->assertNull($template->fresh()->banner_image);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_templated_message_renders_branded_shell_and_embeds_images(): void
    {
        $html = (new TemplatedMessage('Subject', '# Hello **world**', []))->render();

        // Images are hosted URLs (no CID/data embeds → no Gmail "attachments").
        // (The CTA buttons are baked into the footer image, not HTML text.)
        $this->assertStringContainsString('<img src="http', $html);
        $this->assertStringNotContainsString('src="cid:', $html);
        $this->assertStringNotContainsString('src="data:', $html);
        $this->assertStringContainsString('Hello', $html);
        $this->assertStringContainsString('Location', $html);
    }
}
