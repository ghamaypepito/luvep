<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_uses_the_selected_cohort_and_appointment_dates(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 29)->startOfDay());
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $lead = ['first_name' => 'Demo', 'last_name' => 'Test'];
        $id = DB::table('leads')->insertGetId($lead + [
            'created_at' => now(), 'is_student' => true, 'is_immigration_case' => true,
        ]);
        DB::table('leads')->insert($lead + ['created_at' => now()->subDay()]);
        DB::table('leads')->insert($lead + ['created_at' => now()->subMonth(), 'is_accommodation_client' => true]);
        foreach ([false, true] as $completed) {
            DB::table('lead_tasks')->insert(['lead_id' => $id, 'title' => 'Task', 'completed' => $completed, 'created_at' => now()]);
        }
        DB::table('bookings')->insert($lead + [
            'email' => 'test@example.org', 'consultant_name' => 'Example',
            'service_type' => 'Consultation', 'appointment_date' => '2026-12-30', 'created_at' => now(),
        ]);

        $this->get('/admin/dashboard?period=Day')->assertOk()->assertInertia(fn ($page) => $page
            ->component('admin/Dashboard')->where('kpis.leads', 1)->where('kpis.converted', 1)
            ->where('kpis.open_tasks', 1)->where('kpis.bookings', 0)->has('bookings', 0)
            ->has('months', 6)->where('months.5.1', 2)->where('months.4.1', 1));
        $this->get('/admin/dashboard?period=Week')->assertOk()->assertInertia(fn ($page) => $page
            ->where('kpis.leads', 2)->where('kpis.converted', 1)->where('kpis.bookings', 1)
            ->has('bookings', 1)->missing('bookings.0.email')->missing('bookings.0.amount')->missing('bookings.0.manage_token'));
        $this->get('/admin/dashboard')->assertInertia(fn ($page) => $page->where('period', 'Month')->where('kpis.leads', 2));
        $this->get('/admin/dashboard?period=Year')->assertInertia(fn ($page) => $page->where('kpis.leads', 3)->where('kpis.converted', 2));
        $this->actingAs(User::factory()->create(['role' => 'education']))->get('/admin/dashboard')->assertForbidden();
    }
}
