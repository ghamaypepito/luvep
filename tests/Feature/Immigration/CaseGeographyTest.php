<?php

namespace Tests\Feature\Immigration;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CaseGeographyTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_editor_standardizes_geography_and_rejects_new_unlisted_values(): void
    {
        $staff = User::factory()->create(['role' => 'immigration']);
        $case = Lead::create([
            'first_name' => 'Test', 'last_name' => 'Applicant', 'email' => 'case-geography@example.test',
            'is_immigration_case' => true, 'citizenship' => '  iNDIAN ', 'residence_country' => 'NEW   ZEALAND',
        ]);
        $url = "/portal/immigration/cases/{$case->id}/personal";
        $identity = ['first_name' => $case->first_name, 'email' => $case->email];
        $this->actingAs($staff)->post($url, $identity + [
            'citizenship' => $case->citizenship, 'residence_country' => $case->residence_country,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Indian', $case->fresh()->citizenship);
        $this->assertSame('New Zealand', $case->fresh()->residence_country);

        $this->postJson($url, $identity + [
            'citizenship' => 'Indain', 'residence_country' => 'New Zeelnd',
        ])->assertUnprocessable()->assertJsonValidationErrors(['citizenship', 'residence_country']);
        $this->assertSame('Indian', $case->fresh()->citizenship);
        $this->assertSame('New Zealand', $case->fresh()->residence_country);
    }

    public function test_unlisted_existing_values_survive_unrelated_edits_and_can_be_replaced_or_cleared(): void
    {
        $staff = User::factory()->create(['role' => 'immigration']);
        $case = Lead::create([
            'first_name' => 'Legacy', 'last_name' => 'Applicant', 'email' => 'legacy-geography@example.test',
            'is_immigration_case' => true, 'citizenship' => ' Legacy nationality ', 'residence_country' => 'Undetermined',
        ]);
        $url = "/portal/immigration/cases/{$case->id}/personal";
        $identity = ['first_name' => $case->first_name, 'email' => $case->email];

        $this->actingAs($staff)->post($url, $identity + [
            'citizenship' => $case->citizenship, 'residence_country' => $case->residence_country, 'phone' => '0210000000',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(' Legacy nationality ', $case->fresh()->citizenship);
        $this->assertSame('Undetermined', $case->fresh()->residence_country);
        $this->assertSame('0210000000', $case->fresh()->phone);

        $this->post($url, $identity + [
            'citizenship' => 'Filipino', 'residence_country' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Filipino', $case->fresh()->citizenship);
        $this->assertNull($case->fresh()->residence_country);
    }
}
