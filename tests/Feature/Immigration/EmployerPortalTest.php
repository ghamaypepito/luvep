<?php

namespace Tests\Feature\Immigration;

use App\Models\ImmigrationEmployer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EmployerPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_request_but_only_a_designated_staff_member_can_generate_and_copy_credentials(): void
    {
        $this->withoutVite();
        Mail::shouldReceive('raw')->once()->withArgs(function (string $body, callable $configure): bool {
            $message = new Email;
            $configure(new Message($message));

            return str_contains($body, 'Login URL:') && $message->getTo()[0]->getAddress() === 'employer@example.test';
        })->andReturn(true);
        $nova = User::factory()->create(['role' => 'immigration_manager', 'module_permissions' => ['portal_invitation']]);
        $eireen = User::factory()->create(['role' => 'immigration_manager', 'module_permissions' => ['employer_portal_invitation']]);
        $employer = $this->company('Synthetic Employer', 'employer@example.test');
        $requests = '/admin/portal-invitations/employers';
        $requestAccess = '/portal/immigration/employers/'.$employer->id.'/request-access';
        $generate = $requests.'/'.$employer->id.'/generate';

        $this->actingAs($nova)->post($requestAccess)->assertSessionHasNoErrors();
        $this->assertEquals($nova->id, $employer->fresh()->portal_requested_by);
        $this->post($requestAccess)->assertSessionHasErrors('error');
        $this->get($requests)->assertForbidden();
        $this->post($generate)->assertForbidden();
        $this->assertNull($employer->portalAccount);

        $this->actingAs($eireen)->post($generate)->assertRedirect($requests);
        $account = $employer->fresh()->portalAccount;
        $this->assertSame(User::ROLE_EMPLOYER, $account->role);
        $this->assertSame('employer@example.test', $account->email);
        $response = $this->get($requests)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertInertia(fn (Assert $page) => $page
            ->component('admin/EmployerPortalInvitations')->where('credentials.email', $account->email)
            ->where('credentials.password', fn ($shown) => strlen($shown) >= 24)->etc());
        $password = $response->inertiaProps('credentials.password');
        $this->assertTrue(Hash::check($password, $account->password));
        $this->get($requests)->assertInertia(fn (Assert $page) => $page->where('credentials', null)->etc());
        $this->post($generate)->assertSessionHasErrors('error');
        $this->assertSame(1, User::where('immigration_employer_id', $employer->id)->count());

        $this->post('/logout');
        $this->post('/login', ['email' => $account->email, 'password' => $password])->assertRedirect('/portal/employer/dashboard');
        $this->get('/portal/immigration/employers')->assertForbidden();
        $this->get('/portal/tickets')->assertForbidden();
    }

    public function test_employer_dashboard_returns_only_its_own_company_and_job_statuses(): void
    {
        $this->withoutVite();
        $own = $this->company('Visible Company', 'owner@example.test');
        $other = $this->company('Private Company', 'other@example.test');
        $account = $own->portalAccount()->create(['name' => 'Owner', 'email' => $own->contact_email, 'role' => User::ROLE_EMPLOYER, 'password' => 'test-password-123']);
        $own->jobChecks()->create(['role_title' => 'Cook', 'stage' => 'intake', 'details' => ['notes' => 'Staff-only notes']]);
        $other->jobChecks()->create(['role_title' => 'Private Job', 'stage' => 'intake', 'details' => []]);

        $this->actingAs($account)->get('/portal/employer/dashboard?employer='.$other->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('employer.legal_name', 'Visible Company')
                ->has('jobChecks.data', 1)->where('jobChecks.data.0.role_title', 'Cook')->missing('jobChecks.data.0.details'));
        $this->post('/portal/employer/password', [
            'current_password' => 'test-password-123', 'password' => 'Different-strong-password-123', 'password_confirmation' => 'Different-strong-password-123',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Different-strong-password-123', $account->fresh()->password));
        $this->actingAs(User::factory()->create(['role' => 'immigration_manager']))->get('/portal/employer/dashboard')->assertForbidden();
    }

    public function test_portal_migration_can_be_reapplied_without_losing_existing_staff_or_employers(): void
    {
        $staff = User::factory()->create(['role' => 'immigration']);
        $company = $this->company('Existing Company', 'company@example.test');
        $migration = require database_path('migrations/2026_12_01_110000_add_employer_portal_access.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('users', 'immigration_employer_id'));
        $migration->up();

        $this->assertNotNull($staff->fresh());
        $this->assertNotNull($company->fresh());
        $this->assertTrue(Schema::hasColumn('users', 'immigration_employer_id'));
    }

    private function company(string $name, string $email): ImmigrationEmployer
    {
        return ImmigrationEmployer::create(['legal_name' => $name, 'employer_identifier' => $name, 'contact_email' => $email]);
    }
}
