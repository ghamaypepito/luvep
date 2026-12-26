<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EducationVisaApplicationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_education_staff_and_admin_can_open_the_presentation(): void
    {
        $path = '/portal/education/visa-application-process';

        $this->get($path)->assertRedirect('/login');

        foreach (['education', 'admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get($path)->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('portal/education/VisaApplicationProcess')
                    ->missing('currentStep')
                );
        }

        $this->actingAs(User::factory()->create(['role' => 'lead']))->get($path)->assertForbidden();
    }
}
