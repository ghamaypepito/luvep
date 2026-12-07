<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\RentRoll;
use App\Support\WeeklyRentCharge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as AssertInertia;
use Tests\TestCase;

class RentUtilitiesTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        return User::where('email', 'janille@janilles.me')->first()
            ?? User::factory()->create(['role' => 'accommodation', 'email' => 'janille@janilles.me']);
    }

    private function property(array $o = []): Property
    {
        return Property::create(array_merge([
            'name' => 'Test House', 'rent_single' => 200, 'status' => 'available',
            'is_active' => true, 'total_rooms' => 4, 'code' => '1', 'address' => '1 Test St',
        ], $o));
    }

    private function tenant(Property $p, array $o = []): Tenant
    {
        return Tenant::create(array_merge([
            'property_id' => $p->id, 'first_name' => 'Jane', 'family_name' => 'Doe',
            'contract_type' => 'fixed_term', 'contract_start' => '2026-01-01', 'current_status' => 'active',
            'weekly_rent_nzd' => 350, 'weekly_utilities_nzd' => 40,
        ], $o));
    }

    public function test_index_preserves_old_payments_without_inventing_a_due(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23', 'Pacific/Auckland'));
        $p = $this->property(['address' => '21 Vazey Way', 'code' => '1']);
        $t = $this->tenant($p, ['first_name' => 'Michaella', 'family_name' => 'Lee']);

        $start = RentRoll::snapToMonday(Carbon::parse('2026-05-25'));
        foreach (range(0, 2) as $i) {
            RentPayment::create([
                'tenant_id' => $t->id,
                'week_start' => $start->copy()->addWeeks($i)->toDateString(),
                'amount_nzd' => 390,
            ]);
        }

        $this->actingAs($this->staff())
            ->get('/portal/accommodation/rent-utilities?start='.$start->toDateString().'&weeks=18')
            ->assertInertia(fn (AssertInertia $page) => $page
                ->component('portal/accommodation/RentUtilities', false)
                ->has('weeks', 18)
                ->where('window.weeks', 18)
                ->has('groups', 1)
                ->where('groups.0.property_address', '21 Vazey Way')
                ->has('groups.0.tenants', 1)
                ->where('groups.0.tenants.0.display_name', 'Michaella Lee')
                ->where('groups.0.tenants.0.weekly.2026-05-25.due', null)
                ->where('groups.0.tenants.0.weekly.2026-05-25.received', fn ($v) => $v == 390)
            );
    }

    public function test_index_falls_back_to_property_name_when_address_missing(): void
    {
        // A listing with a name but no street address / code (e.g. "Mt Roskill
        // Student House") must show the name, not a dash.
        $p = Property::create([
            'name' => 'Mt Roskill Student House', 'rent_single' => 200, 'status' => 'available',
            'is_active' => true, 'total_rooms' => 4,
        ]);
        $this->tenant($p);

        $this->actingAs($this->staff())->get('/portal/accommodation/rent-utilities')
            ->assertInertia(fn (AssertInertia $page) => $page
                ->where('groups.0.property_address', 'Mt Roskill Student House'));
    }

    public function test_rent_roll_uses_the_properties_default_order(): void
    {
        $this->tenant($this->property(['code' => '10', 'address' => 'A Street']));
        $this->tenant($this->property(['code' => '2', 'address' => 'Z Street']));
        $this->actingAs($this->staff())->get('/portal/accommodation/rent-utilities')->assertInertia(fn (AssertInertia $page) => $page
            ->where('groups.0.property_address', 'Z Street')
            ->where('groups.1.property_address', 'A Street'));
    }

    public function test_index_can_show_an_unset_current_weekly_rate(): void
    {
        $p = $this->property();
        $this->tenant($p, ['weekly_rent_nzd' => 0, 'weekly_utilities_nzd' => 0]);

        $this->actingAs($this->staff())->get('/portal/accommodation/rent-utilities')
            ->assertInertia(fn (AssertInertia $page) => $page
                ->where('groups.0.tenants.0.weekly.'.WeeklyRentCharge::currentWeek().'.due', fn ($v) => $v == 0));
    }

    public function test_save_rent_utilities_updates_tenant(): void
    {
        $p = $this->property();
        $t = $this->tenant($p, ['weekly_rent_nzd' => 0, 'weekly_utilities_nzd' => 0]);

        $this->actingAs($this->staff())
            ->from('/portal/accommodation/rent-utilities')
            ->patch("/portal/accommodation/rent-utilities/tenants/{$t->id}/rent", [
                'weekly_rent_nzd' => 200, 'weekly_utilities_nzd' => 50,
            ])->assertRedirect();

        $fresh = $t->fresh();
        $this->assertEquals('200.00', $fresh->weekly_rent_nzd);
        $this->assertEquals('50.00', $fresh->weekly_utilities_nzd);
        $this->assertEquals('250.00', $fresh->weekly_total_due);
    }

    public function test_save_rent_utilities_rejects_negative(): void
    {
        $p = $this->property();
        $t = $this->tenant($p);

        $this->actingAs($this->staff())
            ->from('/portal/accommodation/rent-utilities')
            ->patch("/portal/accommodation/rent-utilities/tenants/{$t->id}/rent", ['weekly_rent_nzd' => -5])
            ->assertSessionHasErrors(['weekly_rent_nzd']);
    }

    public function test_index_excludes_vacated_tenants(): void
    {
        $p = $this->property();
        $this->tenant($p, ['first_name' => 'Active', 'current_status' => 'active']);
        $this->tenant($p, ['first_name' => 'Gone', 'current_status' => 'vacated']);

        $this->actingAs($this->staff())->get('/portal/accommodation/rent-utilities')
            ->assertInertia(fn (AssertInertia $page) => $page
                ->has('groups.0.tenants', 1)
                ->where('groups.0.tenants.0.display_name', 'Active Doe'));
    }

    public function test_totals_only_count_payments_inside_window(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23', 'Pacific/Auckland'));
        $p = $this->property();
        $t = $this->tenant($p, ['weekly_rent_nzd' => 150, 'weekly_utilities_nzd' => 0]);
        $start = RentRoll::snapToMonday(Carbon::parse('2026-05-25'));
        RentPayment::create(['tenant_id' => $t->id, 'week_start' => $start->toDateString(), 'amount_nzd' => 150]);
        RentPayment::create(['tenant_id' => $t->id, 'week_start' => $start->copy()->subWeeks(5)->toDateString(), 'amount_nzd' => 999]);

        $this->actingAs($this->staff())
            ->get('/portal/accommodation/rent-utilities?start='.$start->toDateString().'&weeks=4')
            ->assertInertia(fn (AssertInertia $page) => $page
                ->has('groups.0.tenants.0.weekly', 1)
                ->where('groups.0.tenants.0.weekly.2026-05-25.received', fn ($v) => $v == 150.0));
    }

    public function test_new_rates_apply_next_week_and_previous_due_stays_with_its_property(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 08:00', 'Pacific/Auckland'));
        $oldProperty = $this->property(['code' => '1']);
        $newProperty = $this->property(['code' => '2']);
        $tenant = $this->tenant($oldProperty);
        $this->actingAs($this->staff())
            ->patch("/portal/accommodation/rent-utilities/tenants/{$tenant->id}/payment", [
                'week_start' => '2026-11-23', 'amount' => 380,
            ])->assertSessionHasNoErrors();

        $tenant->update(['weekly_rent_nzd' => 400, 'property_id' => $newProperty->id]);
        $this->travelTo(Carbon::parse('2026-11-30 08:00', 'Pacific/Auckland'));
        WeeklyRentCharge::capturePortfolio();
        WeeklyRentCharge::capturePortfolio();

        $groups = $this->get('/portal/accommodation/rent-utilities?start=2026-11-23&weeks=2')->assertOk()->inertiaProps()['groups'];
        $this->assertSame($oldProperty->id, $groups[0]['property_id']);
        $this->assertEquals(['due' => 390, 'received' => 380, 'captured' => true], $groups[0]['tenants'][0]['weekly']['2026-11-23']);
        $this->assertSame($newProperty->id, $groups[1]['property_id']);
        $this->assertEquals(['due' => 440, 'received' => null, 'captured' => true], $groups[1]['tenants'][0]['weekly']['2026-11-30']);
        $this->assertDatabaseCount(WeeklyRentCharge::TABLE, 2);
    }

    public function test_weeks_param_is_clamped(): void
    {
        $this->property();
        $this->actingAs($this->staff())->get('/portal/accommodation/rent-utilities?weeks=999')
            ->assertInertia(fn (AssertInertia $page) => $page->where('window.weeks', 30)->has('weeks', 30));
        $this->actingAs($this->staff())->get('/portal/accommodation/rent-utilities?weeks=0')
            ->assertInertia(fn (AssertInertia $page) => $page->where('window.weeks', 1));
    }

    public function test_finance_entry_rates_apply_from_effective_week_and_archive_keeps_payment_history(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 08:00', 'Pacific/Auckland'));
        $property = $this->property();
        $tenant = $this->tenant($property);
        $base = '/portal/accommodation/rent-utilities';
        $entry = $base."/tenants/{$tenant->id}/entry";
        $this->actingAs($this->staff())->patch($base."/tenants/{$tenant->id}/payment", [
            'week_start' => '2026-11-23', 'amount' => 380, 'received_on' => '2026-11-23',
        ])->assertSessionHasNoErrors();
        $rate = ['action' => 'edit', 'display_name' => 'Finance name', 'weekly_rent_nzd' => 400, 'weekly_utilities_nzd' => 50];
        foreach (['2026-11-16', '2026-11-23', '2026-12-01'] as $invalidWeek) {
            $this->patchJson($entry, [...$rate, 'effective_week' => $invalidWeek])->assertJsonValidationErrors('effective_week');
        }
        $this->patch($entry, [...$rate, 'effective_week' => '2026-12-07'])->assertSessionHasNoErrors();
        $url = $base.'?start=2026-11-23&weeks=3';
        $row = $this->get($url)->assertOk()->inertiaProps()['groups'][0]['tenants'][0];
        $this->assertSame('Finance name', $row['display_name']);
        $this->assertEquals(390, $row['weekly']['2026-11-30']['due']);
        $this->assertEquals(450, $row['weekly']['2026-12-07']['due']);

        $this->travelTo(Carbon::parse('2026-12-07 08:00', 'Pacific/Auckland'));
        WeeklyRentCharge::capturePortfolio();
        $this->assertDatabaseHas(WeeklyRentCharge::TABLE, [
            'tenant_id' => $tenant->id, 'property_id' => $property->id,
            'week_start' => '2026-12-07', 'due_nzd' => 450,
        ]);
        $this->patchJson($entry, ['action' => 'archive'])->assertJsonValidationErrors('confirmed');
        $this->patch($entry, ['action' => 'archive', 'confirmed' => true])->assertSessionHasNoErrors();
        $this->assertSame([], $this->get($url)->assertOk()->inertiaProps()['groups']);
        $history = $this->get($url.'&view=archived')->assertOk()->inertiaProps()['groups'][0]['tenants'][0]['weekly'];
        $this->assertEquals(390, $history['2026-11-23']['due']);
        $this->assertEquals(380, $history['2026-11-23']['received']);
        $this->assertSame('2026-11-23', $history['2026-11-23']['received_on']);
        $this->assertSame('active', $tenant->fresh()->current_status);
        $this->assertSame('Jane Doe', $tenant->fresh()->display_name);
        $this->assertEquals(350, $tenant->fresh()->weekly_rent_nzd);
        $this->patch($entry, ['action' => 'restore'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->get($url)->assertOk()->inertiaProps()['groups']);
    }

    public function test_adding_an_incoming_tenant_links_the_existing_record_without_activating_it(): void
    {
        $property = $this->property([
            'code' => '#09', 'address' => '7/122 Archibald Road Kelston Auckland New Zealand 0602',
        ]);
        $tenant = $this->tenant($property, ['current_status' => 'pending_payment']);
        $url = '/portal/accommodation/rent-utilities';
        $this->actingAs($this->staff());
        $this->assertSame($tenant->id, $this->get($url)->assertOk()->inertiaProps()['incomingTenants'][0]['id']);
        $this->patch($url."/tenants/{$tenant->id}/entry", ['action' => 'add'])->assertSessionHasNoErrors();
        $group = $this->get($url)->assertOk()->inertiaProps()['groups'][0];
        $this->assertSame('7/122 Archibald Road, Kelston', $group['property_address']);
        $this->assertSame($property->id, $group['property_id']);
        $this->assertSame($tenant->id, $group['tenants'][0]['id']);
        $this->assertTrue($group['tenants'][0]['incoming']);
        $this->assertSame('pending_payment', $tenant->fresh()->current_status);
        $this->assertDatabaseCount('accommodation_tenants', 1);
    }

    public function test_save_payment_upserts_and_updates(): void
    {
        $p = $this->property();
        $t = $this->tenant($p);
        $monday = RentRoll::snapToMonday(Carbon::parse('2026-06-17'))->toDateString();

        $this->actingAs($this->staff())
            ->from('/portal/accommodation/rent-utilities')
            ->patch("/portal/accommodation/rent-utilities/tenants/{$t->id}/payment", ['week_start' => '2026-06-17', 'amount' => 250])
            ->assertRedirect();
        // Assert through the model so the date check is DB-agnostic: MySQL's DATE
        // column drops the time, but SQLite (test DB) keeps "00:00:00", which would
        // break a literal assertDatabaseHas on the bare date string.
        $payment = RentPayment::where('tenant_id', $t->id)->first();
        $this->assertNotNull($payment);
        $this->assertSame($monday, $payment->week_start->toDateString());
        $this->assertSame(250.0, (float) $payment->amount_nzd);

        $this->actingAs($this->staff())
            ->patch("/portal/accommodation/rent-utilities/tenants/{$t->id}/payment", ['week_start' => '2026-06-17', 'amount' => 300]);
        $this->assertDatabaseCount('accommodation_rent_payments', 1);
        $this->assertSame(300.0, (float) RentPayment::where('tenant_id', $t->id)->first()->amount_nzd);
    }

    public function test_save_payment_zero_or_blank_deletes(): void
    {
        $p = $this->property();
        $t = $this->tenant($p);
        $monday = RentRoll::snapToMonday(Carbon::parse('2026-06-17'))->toDateString();
        RentPayment::create(['tenant_id' => $t->id, 'week_start' => $monday, 'amount_nzd' => 250]);

        $this->actingAs($this->staff())
            ->patch("/portal/accommodation/rent-utilities/tenants/{$t->id}/payment", ['week_start' => '2026-06-17', 'amount' => 0]);
        $this->assertDatabaseMissing('accommodation_rent_payments', ['tenant_id' => $t->id, 'week_start' => $monday]);
    }

    public function test_save_payment_rejects_negative(): void
    {
        $p = $this->property();
        $t = $this->tenant($p);

        $this->actingAs($this->staff())
            ->from('/portal/accommodation/rent-utilities')
            ->patch("/portal/accommodation/rent-utilities/tenants/{$t->id}/payment", ['week_start' => '2026-06-17', 'amount' => -5])
            ->assertSessionHasErrors(['amount']);
    }
}
