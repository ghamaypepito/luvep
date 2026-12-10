<?php

namespace Tests\Feature\Education;

use App\Models\Program;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeaturedEducationProgramsTest extends TestCase
{
    use RefreshDatabase;

    public function test_education_staff_can_publish_and_reorder_ten_catalogue_programmes(): void
    {
        $school = School::create(['name' => 'Wintec', 'slug' => 'wintec']);
        $secondSchool = School::create(['name' => 'Test Institute', 'logo_path' => 'schools/test.png']);
        $draftSchool = School::create(['name' => 'A draft provider']);
        $first = $this->programme('Engineering Technology', $school);
        $this->programme('Engineering Technology', $secondSchool);
        $this->programme('Engineering Technology', $draftSchool, 'draft');

        $selection = collect([$first->id])->concat(collect(range(2, 10))
            ->map(fn ($index) => $this->programme("Featured programme {$index}")->id));

        $this->actingAs(User::factory()->create(['role' => 'education']));
        $this->get('/portal/education/programs')->assertInertia(fn ($page) => $page
            ->component('portal/education/Programs')->has('featuredCatalog.cards', 11)->etc());

        $route = '/portal/education/programs/best-10';
        $this->from('/portal/education/programs')->post($route, ['program_ids' => $selection->all()])
            ->assertRedirect('/portal/education/programs')->assertSessionHasNoErrors();

        $this->get('/education-journey')->assertInertia(fn ($page) => $page
            ->has('featuredPrograms', 10)
            ->where('featuredPrograms.0.title', 'Engineering Technology')
            ->where('featuredPrograms.0.level', 7)
            ->where('featuredPrograms.0.href', '/program-details/'.$first->slug)
            ->has('featuredPrograms.0.schools', 2)
            ->where('featuredPrograms.0.schools.0.name', 'Wintec')
            ->where('featuredPrograms.0.schools.0.logo_url', asset('images/featured-school-logos/wintec.webp'))
            ->where('featuredPrograms.0.schools.1.logo_url', $secondSchool->logo_url)
            ->etc());

        $this->from('/portal/education/programs')->post($route, ['program_ids' => $selection->reverse()->values()->all()])
            ->assertRedirect('/portal/education/programs')->assertSessionHasNoErrors();
        $this->get('/education-journey')->assertInertia(fn ($page) => $page
            ->where('featuredPrograms.0.title', 'Featured programme 10')
            ->where('featuredPrograms.9.title', 'Engineering Technology')->etc());
    }

    public function test_unpublished_and_duplicate_qualifications_are_rejected_and_other_portals_cannot_publish(): void
    {
        $ids = collect(range(1, 10))->map(fn ($index) => $this->programme("Featured programme {$index}")->id);
        $draft = $this->programme('Draft', status: 'draft');
        $duplicate = $this->programme('Featured programme 1');
        $route = '/portal/education/programs/best-10';

        $this->actingAs(User::factory()->create(['role' => 'accommodation']))
            ->post($route, ['program_ids' => $ids->all()])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'education']));
        foreach ([$ids->take(9), $ids->take(9)->push($draft->id), $ids->take(9)->push($duplicate->id)] as $invalid) {
            $this->from('/portal/education/programs')->post($route, ['program_ids' => $invalid->all()])
                ->assertSessionHasErrors('program_ids');
        }

        $this->get('/education-journey')->assertInertia(fn ($page) => $page->where('featuredPrograms', null)->etc());
    }

    private function programme(string $title, ?School $school = null, string $status = 'published'): Program
    {
        return Program::create([
            'title' => $title,
            'school_id' => $school?->id,
            'level' => 7,
            'category' => 'bachelors',
            'status' => $status,
        ]);
    }
}
