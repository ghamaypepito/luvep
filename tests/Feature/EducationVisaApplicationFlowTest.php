<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EducationVisaApplicationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_shareable_guide_needs_no_account_and_carries_no_case_data(): void
    {
        $this->get('/education/visa-application-process?lead_id=123')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('education-journey/VisaApplicationProcess')
                ->missing('lead')
                ->missing('currentStep')
            );
    }
}
