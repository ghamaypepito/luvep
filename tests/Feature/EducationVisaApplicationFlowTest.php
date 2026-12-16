<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EducationVisaApplicationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_in_clients_can_open_the_general_guide(): void
    {
        $path = '/portal/lead/visa-application-process';

        $this->get($path)->assertRedirect('/login');

        foreach (['lead', 'admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get($path)->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('portal/lead/VisaApplicationProcess')
                    ->missing('currentStep')
                );
        }

        $this->actingAs(User::factory()->create(['role' => 'education']))->get($path)->assertForbidden();
    }
}
