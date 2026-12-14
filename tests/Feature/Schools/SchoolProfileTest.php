<?php

namespace Tests\Feature\Schools;

use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SchoolProfileTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Auckland Institute of Studies',
            'country' => 'New Zealand',
            'city' => 'Auckland',
            'website' => 'https://www.ais.ac.nz',
            'status' => 'active',
            'contacts' => [
                ['name' => 'Nicci Bernelle Aguilar', 'role' => 'Regional Recruitment Manager', 'email' => 'nicci@ais.ac.nz', 'phone' => '+639603180698'],
                ['name' => 'Riza Ambadar', 'role' => 'International Manager', 'email' => 'riza@ais.ac.nz', 'phone' => '+64 21 184 3880'],
            ],
            'portal_username' => 'dev@epathways.co.nz',
            'portal_password' => 'UP.ep2024',
            'portal_link' => 'https://enroller.app/new-zealand',
        ], $over);
    }

    public function test_admin_can_create_school_with_contact_portal_and_agreement(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/admin/schools', $this->payload([
            'agreement_file' => UploadedFile::fake()->create('agreement.pdf', 100, 'application/pdf'),
        ]))->assertRedirect();

        $school = School::first();
        $this->assertCount(2, $school->contacts);
        $this->assertSame('Nicci Bernelle Aguilar', $school->contacts[0]['name']);
        $this->assertSame('International Manager', $school->contacts[1]['role']);
        $this->assertSame('UP.ep2024', $school->portal_password);
        $this->assertNotNull($school->agreement_path);
        $this->assertSame('agreement.pdf', $school->agreement_name);
        Storage::disk('local')->assertExists($school->agreement_path);
    }

    public function test_logo_upload_is_stored_and_exposed(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/admin/schools', $this->payload([
            'logo' => UploadedFile::fake()->image('logo.png', 200, 200),
        ]))->assertRedirect();

        $school = School::first();
        $this->assertNotNull($school->logo_path);
        Storage::disk('public')->assertExists($school->logo_path);
        $this->assertNotNull($school->logo_url);
    }

    public function test_empty_contact_rows_are_dropped(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/schools', $this->payload([
            'contacts' => [
                ['name' => 'Real Person', 'role' => '', 'email' => 'real@x.com', 'phone' => ''],
                ['name' => '', 'role' => '', 'email' => '', 'phone' => ''], // blank → dropped
            ],
        ]))->assertRedirect();

        $school = School::first();
        $this->assertCount(1, $school->contacts);
        $this->assertSame('Real Person', $school->contacts[0]['name']);
    }

    public function test_only_named_staff_accounts_can_view_or_download_school_agreements(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('school-agreements/test.pdf', 'synthetic agreement');
        $school = School::create($this->payload([
            'agreement_path' => 'school-agreements/test.pdf',
            'agreement_name' => 'restricted-test.pdf',
        ]));

        $allowed = [
            ['eireen@dimmigration.co', 'admin'],
            ['dinah@luvep.com', 'admin'],
            ['dev@dimmigration.co', 'super_admin'],
        ];
        $denied = [
            ['ordinary-admin@example.test', 'admin', true],
            ['ordinary-super-admin@example.test', 'super_admin', true],
            ['ordinary-education@example.test', 'education', true],
            ['dev@luvep.com', 'admin', true],
        ];
        $portals = [
            '/admin' => 'admin/SchoolProfile',
            '/portal/education' => 'portal/education/SchoolProfile',
        ];

        foreach ($allowed as [$email, $role]) {
            $user = User::factory()->create(compact('email', 'role'));
            $user->forceFill(['school_agreement_access' => true])->save();
            $this->actingAs($user);

            foreach ($portals as $base => $component) {
                $agreement = "{$base}/schools/{$school->id}/agreement";
                $this->get("{$base}/schools/{$school->id}/profile")->assertOk()
                    ->assertInertia(fn (Assert $p) => $p->component($component)
                        ->where('workspace.school.id', $school->id)
                        ->has('workspace.records')
                        ->has('school.contacts', 2)
                        ->where('canViewAgreement', true)
                        ->where('hasAgreement', true)
                        ->where('agreementUrl', $agreement)
                        ->where('school.agreement_name', 'restricted-test.pdf')
                        ->missing('school.agreement_path'));
                $this->get($agreement)->assertOk()->assertDownload('restricted-test.pdf');
            }
        }

        foreach ($denied as [$email, $role, $is_active]) {
            $user = User::factory()->create(compact('email', 'role', 'is_active'));
            $this->actingAs($user);

            foreach ($portals as $base => $component) {
                $this->get("{$base}/schools")->assertOk()
                    ->assertInertia(fn (Assert $p) => $p->missing('schools.0.agreement_name'));
                $this->get("{$base}/schools/{$school->id}/profile")->assertOk()
                    ->assertInertia(fn (Assert $p) => $p->component($component)
                        ->where('workspace.school.id', $school->id)
                        ->has('school.contacts', 2)
                        ->where('canViewAgreement', false)
                        ->where('hasAgreement', false)
                        ->where('agreementUrl', null)
                        ->missing('school.agreement_name')
                        ->missing('school.agreement_path'));
                $this->get("{$base}/schools/{$school->id}/agreement")->assertForbidden();
            }
        }

        $target = User::where('email', 'eireen@dimmigration.co')->firstOrFail();
        $superAdmin = User::where('email', 'ordinary-super-admin@example.test')->firstOrFail();
        $this->actingAs($superAdmin)->withSession(['user_view' => ['target_id' => $target->id, 'token' => 'qa-view']]);
        $this->get("/admin/schools/{$school->id}/agreement")->assertForbidden();
    }

    public function test_update_replaces_the_agreement_file(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/schools', $this->payload([
            'agreement_file' => UploadedFile::fake()->create('old.pdf', 20, 'application/pdf'),
        ]));
        $school = School::first();
        $oldPath = $school->agreement_path;

        $this->actingAs($admin)->post("/admin/schools/{$school->id}", $this->payload([
            'agreement_file' => UploadedFile::fake()->create('new.pdf', 30, 'application/pdf'),
        ]))->assertRedirect();

        $school->refresh();
        $this->assertSame('new.pdf', $school->agreement_name);
        $this->assertNotSame($oldPath, $school->agreement_path);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($school->agreement_path);
    }
}
