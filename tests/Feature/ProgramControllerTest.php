<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProgramControllerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'NZ Diploma in Enrolled Nursing',
            'institution' => 'Wintec',
            'location' => 'Auckland',
            'level' => 5,
            'category' => 'diplomas',
            'status' => 'published',
            'price_text' => 'Contact for price',
            'description' => 'About this program.',
            'intake_months' => 'February, July',
            'duration_months' => 18,
            'credits' => 180,
            'residency_points' => 3,
            'hours_per_week' => '25', // free text — form posts always send a string
            'entry_requirements' => [
                ['intro' => 'NCEA Level 2.', 'bullets' => []],
            ],
            'specialization' => 'Clinical practice.',
            'employment_outcomes' => [
                ['intro' => 'Hospitals.', 'bullets' => []],
            ],
            'post_study' => 'PSWV.',
            'other_benefits' => ['Free uniform', 'Industry mentor'],
            'fee_guide' => [
                ['region' => 'India & Subcontinent', 'fee' => 31200],
                ['region' => 'Southeast Asia', 'fee' => 31200],
            ],
            'insurance_fee' => 1000,
            'visa_processing_fee' => 2350,
            'living_expense' => 20000,
            'accommodation' => 'from $180/week',
        ], $overrides);
    }

    public function test_admin_index_requires_auth(): void
    {
        $this->get('/admin/programs')->assertRedirect('/login');
    }

    public function test_admin_can_list_programs(): void
    {
        Program::create($this->payload());

        $response = $this->actingAs($this->admin())->get('/admin/programs');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('admin/Programs')
            ->has('programs', 1)
        );
    }

    public function test_admin_can_create_program_with_image(): void
    {
        Storage::fake('public');

        $payload = $this->payload();
        $payload['image'] = UploadedFile::fake()->create('banner.jpg', 100, 'image/jpeg');

        $response = $this->actingAs($this->admin())->post('/admin/programs', $payload);

        $response->assertRedirect();
        $this->assertDatabaseHas('programs', ['title' => 'NZ Diploma in Enrolled Nursing']);
        $program = Program::first();
        $this->assertNotNull($program->image);
        Storage::disk('public')->assertExists($program->image);
    }

    public function test_admin_create_validates_required_fields(): void
    {
        $response = $this->actingAs($this->admin())->post('/admin/programs', []);

        $response->assertSessionHasErrors(['title', 'level', 'category', 'status']);
    }

    public function test_admin_can_update_program(): void
    {
        $program = Program::create($this->payload());

        $response = $this->actingAs($this->admin())
            ->post('/admin/programs/'.$program->id, $this->payload(['title' => 'Updated Title']));

        $response->assertRedirect();
        $this->assertDatabaseHas('programs', ['id' => $program->id, 'title' => 'Updated Title']);
    }

    public function test_hours_per_week_accepts_a_word(): void
    {
        $response = $this->actingAs($this->admin())
            ->post('/admin/programs', $this->payload(['hours_per_week' => 'Unlimited']));

        $response->assertRedirect();
        $this->assertDatabaseHas('programs', ['title' => 'NZ Diploma in Enrolled Nursing', 'hours_per_week' => 'Unlimited']);
    }

    public function test_admin_update_keeps_existing_image_when_no_new_file(): void
    {
        Storage::fake('public');
        $program = Program::create($this->payload(['image' => 'programs/banners/old.jpg']));
        Storage::disk('public')->put('programs/banners/old.jpg', 'fake');

        $this->actingAs($this->admin())
            ->post('/admin/programs/'.$program->id, $this->payload(['title' => 'Renamed']));

        $program->refresh();
        $this->assertSame('programs/banners/old.jpg', $program->image);
    }

    public function test_admin_can_delete_program(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('programs/banners/x.jpg', 'fake');
        $program = Program::create($this->payload(['image' => 'programs/banners/x.jpg']));

        $response = $this->actingAs($this->admin())->delete('/admin/programs/'.$program->id);

        $response->assertRedirect();
        $this->assertDatabaseMissing('programs', ['id' => $program->id]);
        Storage::disk('public')->assertMissing('programs/banners/x.jpg');
    }

    public function test_public_index_only_shows_published(): void
    {
        Program::create($this->payload(['title' => 'Published', 'status' => 'published']));
        Program::create($this->payload(['title' => 'Draft', 'status' => 'draft']));
        Program::create($this->payload(['title' => 'Archived', 'status' => 'archived']));

        $response = $this->get('/programs-levels');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('programs/ProgramsLevels')
            ->has('programs', 1)
            ->where('programs.0.title', 'Published')
        );
    }

    public function test_doctorate_remains_staff_only_even_with_published_status(): void
    {
        $doctorate = Program::create($this->payload([
            'title' => 'Internal doctorate programme',
            'level' => 10,
            'category' => 'doctorate',
            'status' => 'published',
        ]));
        $masters = Program::create($this->payload([
            'title' => 'Public masters programme',
            'level' => 9,
            'category' => 'masters',
            'status' => 'published',
        ]));

        $this->get('/programs-levels')->assertInertia(fn ($page) => $page
            ->has('programs', 1)
            ->where('programs.0.id', $masters->id));
        $this->get('/fee-guide')->assertInertia(fn ($page) => $page
            ->has('programs', 1)
            ->where('programs.0.id', $masters->id));
        $this->get('/program-details/'.$doctorate->slug)->assertNotFound();
        $this->get('/program-details/'.$masters->slug)->assertOk();
        $this->get('/sitemap.xml')
            ->assertDontSee('/program-details/'.$doctorate->slug)
            ->assertSee('/program-details/'.$masters->slug);

        $this->actingAs($this->admin())->get('/admin/programs')->assertInertia(fn ($page) => $page
            ->has('programs', 2));
    }

    public function test_public_catalog_resolves_school_logos_without_exposing_school_records(): void
    {
        $yoobee = School::create([
            'name' => 'Yoobee Colleges',
            'slug' => 'yoobee-colleges',
            'portal_password' => 'private-test-value',
        ]);
        $wintec = School::create([
            'name' => 'Wintec',
            'logo_path' => 'schools/wintec.png',
        ]);
        Program::create($this->payload(['title' => 'First Yoobee programme', 'institution' => null, 'school_id' => $yoobee->id]));
        Program::create($this->payload(['title' => 'Second Yoobee programme', 'institution' => null, 'school_id' => $yoobee->id]));
        Program::create($this->payload(['title' => 'Wintec programme', 'institution' => 'Wintec']));
        Program::create($this->payload(['title' => 'Massey Diploma in Agriculture', 'institution' => null]));
        Program::create($this->payload(['title' => 'Name only', 'institution' => 'Unlisted provider']));
        Program::create($this->payload(['title' => 'Unknown provider', 'institution' => null]));

        $response = $this->get('/programs-levels')->assertOk();
        $response->assertInertia(fn ($page) => $page->has('programs', 6));
        $response->assertDontSee('private-test-value');

        $programs = collect($response->viewData('page')['props']['programs'])->keyBy('title');
        $yoobeeUrl = asset('images/school-logos/yoobee-colleges.webp');

        $this->assertSame($yoobeeUrl, $programs['First Yoobee programme']['school_logo_url']);
        $this->assertSame($yoobeeUrl, $programs['Second Yoobee programme']['school_logo_url']);
        $this->assertSame('Yoobee Colleges', $programs['First Yoobee programme']['school_name']);
        $this->assertSame($wintec->logo_url, $programs['Wintec programme']['school_logo_url']);
        $this->assertSame(asset('images/school-logos/massey-university.webp'), $programs['Massey Diploma in Agriculture']['school_logo_url']);
        $this->assertSame('Unlisted provider', $programs['Name only']['school_name']);
        $this->assertNull($programs['Name only']['school_logo_url']);
        $this->assertNull($programs['Unknown provider']['school_name']);
        $this->assertFileExists(public_path('images/school-logos/yoobee-colleges.webp'));
    }

    public function test_public_show_returns_404_for_non_published(): void
    {
        $program = Program::create($this->payload(['status' => 'draft']));

        $this->get('/program-details/'.$program->slug)->assertNotFound();
    }

    public function test_public_show_renders_published_program(): void
    {
        $program = Program::create($this->payload(['status' => 'published']));

        $response = $this->get('/program-details/'.$program->slug);

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('programs/ProgramDetails')
            ->where('program.id', $program->id)
        );
    }
    public function test_additional_schools_round_trip_and_publish_their_own_data(): void
    {
        $main = School::create(['name' => 'Main institute', 'logo_path' => 'schools/main.webp']);
        $second = School::create(['name' => 'Second institute', 'logo_path' => 'schools/second.webp']);
        $third = School::create(['name' => 'Third institute']);
        $this->actingAs($this->admin());

        $payload = $this->payload([
            'school_id' => $main->id,
            'tuition_fees' => [['label' => 'Year 1', 'amount' => 18900, 'notes' => 'Full-time']],
            'school_offerings' => json_encode([
                ['school_id' => $second->id, 'tuition_fee' => '22300.50', 'intake_months' => 'April, October', 'location' => 'South Campus', 'specialization' => 'Building methods'],
                ['school_id' => $third->id, 'tuition_fee' => null, 'intake_months' => null, 'location' => 'City Campus', 'specialization' => null],
            ], JSON_THROW_ON_ERROR),
        ]);
        $this->post('/admin/programs', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $program = Program::firstOrFail();

        $this->get('/admin/programs')->assertInertia(fn ($page) => $page
            ->where('programs.0.school_id', $main->id)
            ->where('programs.0.additional_schools.0.id', $second->id)
            ->where('programs.0.additional_schools.0.pivot.intake_months', 'April, October')
            ->where('programs.0.additional_schools.0.pivot.location', 'South Campus')
            ->where('programs.0.additional_schools.0.pivot.specialization', 'Building methods')
            ->where('programs.0.additional_schools.1.id', $third->id)->etc());

        $this->get('/programs-levels')->assertInertia(fn ($page) => $page
            ->has('programs.0.school_offerings', 3)
            ->where('programs.0.school_offerings.0.logo_url', $main->logo_url)
            ->where('programs.0.school_offerings.1.logo_url', $second->logo_url)
            ->where('programs.0.school_offerings.2.name', $third->name)
            ->where('programs.0.school_offerings.2.logo_url', null)
            ->missing('programs.0.additional_schools')->etc());

        $this->get('/program-details/'.$program->slug)->assertInertia(fn ($page) => $page
            ->where('program.tuition_fees.0.amount', 18900)
            ->where('program.school_offerings.0.intake_months', 'February, July')
            ->where('program.school_offerings.1.name', $second->name)
            ->where('program.school_offerings.1.tuition_fee', fn ($fee) => (float) $fee === 22300.50)
            ->where('program.school_offerings.1.intake_months', 'April, October')
            ->where('program.school_offerings.1.location', 'South Campus')
            ->where('program.school_offerings.1.specialization', 'Building methods')
            ->where('program.school_offerings.2.location', 'City Campus')
            ->where('program.school_offerings.2.specialization', null)
            ->missing('program.school_offerings.0.primary')->etc());

        \App\Models\Setting::set(\App\Services\FeaturedEducationPrograms::SETTING, [$program->id], 'json');
        $this->get('/education-journey')->assertInertia(fn ($page) => $page
            ->has('featuredPrograms.0.schools', 3)
            ->where('featuredPrograms.0.schools.1.logo_url', $second->logo_url)
            ->where('featuredPrograms.0.schools.2.name', $third->name)->etc());

        $url = '/admin/programs/'.$program->id;
        $required = $program->only(['title', 'category', 'level', 'status']);
        $this->post($url, $required + ['description' => 'Edit only the description'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(2, $program->additionalSchools()->get());

        $this->post($url, $required + ['school_offerings' => json_encode([
            ['school_id' => $second->id, 'tuition_fee' => '21500.00', 'intake_months' => 'May'],
        ], JSON_THROW_ON_ERROR)])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(1, $program->additionalSchools()->get());
        $this->assertEquals(21500, $program->additionalSchools()->firstOrFail()->pivot->tuition_fee);

        $this->post($url, $required + ['school_offerings' => '[]'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($program->additionalSchools()->exists());
        $this->assertSame($main->id, $program->fresh()->school_id);
        $this->assertSame(18900, $program->fresh()->tuition_fees[0]['amount']);
        $this->assertSame('February, July', $program->fresh()->intake_months);
    }

    public function test_existing_programmes_still_serve_before_the_additive_migration_runs(): void
    {
        \Illuminate\Support\Facades\Schema::drop('program_school_offerings');
        $school = School::create(['name' => 'Existing school']);
        $program = Program::create($this->payload(['school_id' => $school->id]));

        $this->get('/programs-levels')->assertInertia(fn ($page) => $page
            ->where('programs.0.school_offerings.0.name', $school->name)->etc());
        $this->get('/program-details/'.$program->slug)->assertOk();
        $this->get('/education-journey')->assertOk();
        $this->actingAs($this->admin())->get('/admin/programs')->assertOk();
    }

    public function test_additional_school_validation_rejects_duplicates_and_invalid_amounts(): void
    {
        $first = School::create(['name' => 'First school']);
        $second = School::create(['name' => 'Second school']);
        $this->actingAs($this->admin());

        foreach ([
            [[['school_id' => $first->id]], 'school_offerings'],
            [[['school_id' => $second->id], ['school_id' => (string) $second->id]], 'school_offerings.0.school_id'],
            [[['school_id' => $second->id, 'tuition_fee' => '-1.00']], 'school_offerings.0.tuition_fee'],
            [[['school_id' => $second->id, 'tuition_fee' => '15.003']], 'school_offerings.0.tuition_fee'],
            [[['school_id' => 999999]], 'school_offerings.0.school_id'],
        ] as [$offerings, $error]) {
            $this->post('/admin/programs', $this->payload([
                'school_id' => $first->id,
                'school_offerings' => json_encode($offerings, JSON_THROW_ON_ERROR),
            ]))->assertSessionHasErrors($error);
        }

        $this->assertDatabaseCount('programs', 0);
    }

}
