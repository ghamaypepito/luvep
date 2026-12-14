<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every category the Programs UI / validation offers must be storable — the
 * `category` enum once omitted "certificate", which passed validation but blew
 * up the insert on strict MySQL (1265 Data truncated). Cover every supported category.
 */
class ProgramCategoryEnumTest extends TestCase
{
    use RefreshDatabase;

    public static function categories(): array
    {
        return [['certificate'], ['diplomas'], ['bachelors'], ['masters'], ['doctorate']];
    }

    /** @dataProvider categories */
    public function test_staff_can_create_a_program_in_each_category(string $category): void
    {
        $user = User::factory()->create(['role' => 'education']);

        $this->actingAs($user)
            ->post('/portal/education/programs', [
                'title' => "Test {$category} programme",
                'level' => $category === 'doctorate' ? 10 : 5,
                'category' => $category,
                'status' => 'draft',
            ])
            ->assertStatus(302)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('programs', ['category' => $category]);
    }

    public function test_education_staff_can_edit_a_program_to_level_ten_doctorate(): void
    {
        $program = Program::create([
            'title' => 'Internal programme',
            'level' => 9,
            'category' => 'masters',
            'status' => 'draft',
        ]);

        $this->actingAs(User::factory()->create(['role' => 'education']))
            ->post('/portal/education/programs/'.$program->id, [
                'title' => $program->title,
                'level' => 10,
                'category' => 'doctorate',
                'status' => 'draft',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('programs', [
            'id' => $program->id,
            'level' => 10,
            'category' => 'doctorate',
        ]);
    }
}
