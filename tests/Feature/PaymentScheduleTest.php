<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as AssertInertia;
use Tests\TestCase;

class PaymentScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        return User::factory()->create(['role' => 'accommodation']);
    }

    public function test_lists_property_manager_details_and_schedule(): void
    {
        Property::create([
            'name' => 'Mt Roskill Student House', 'rent_single' => 200, 'status' => 'available',
            'is_active' => true, 'total_rooms' => 4, 'code' => '7', 'address' => '7 Test Rd',
            'property_manager_name' => 'John', 'property_manager_phone' => '3495783',
            'property_manager_email' => 'john@email.com', 'pm_payment_schedule' => 'Every Friday',
        ]);

        $this->actingAs($this->staff())->get('/portal/accommodation/payment-schedule')
            ->assertInertia(fn (AssertInertia $page) => $page
                ->component('portal/accommodation/PaymentSchedule')
                ->has('properties', 1)
                ->where('properties.0.address', '7 Test Rd')
                ->where('properties.0.manager_name', 'John')
                ->where('properties.0.manager_phone', '3495783')
                ->where('properties.0.manager_email', 'john@email.com')
                ->where('properties.0.payment_schedule', 'Every Friday'));
    }

    public function test_excludes_inactive_properties(): void
    {
        Property::create([
            'name' => 'Hidden House', 'rent_single' => 200, 'status' => 'available',
            'is_active' => false, 'total_rooms' => 4, 'code' => '8', 'address' => '8 Test Rd',
        ]);

        $this->actingAs($this->staff())->get('/portal/accommodation/payment-schedule')
            ->assertInertia(fn (AssertInertia $page) => $page->has('properties', 0));
    }

    public function test_only_designated_logins_can_manage_schedule_entries(): void
    {
        $property = $this->property([]);
        $path = '/portal/accommodation/payment-schedule';

        foreach (['exaltinfo@luvep.co.nz', 'alane@ferdzservices.com', 'janilles@janilles.me'] as $email) {
            $this->actingAs(User::factory()->create(['role' => 'accommodation', 'email' => $email]))
                ->get($path)
                ->assertInertia(fn (AssertInertia $page) => $page
                    ->where('canManage', true)
                    ->where('availableProperties.0.id', $property->id));
        }

        foreach (['accommodation', 'super_admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->get($path)->assertInertia(fn (AssertInertia $page) => $page
                ->where('canManage', false)
                ->has('availableProperties', 0));
            $this->postJson($path, ['property_id' => $property->id])->assertForbidden();
            $this->patchJson("$path/{$property->id}")->assertForbidden();
            $this->deleteJson("$path/{$property->id}", ['confirmed' => true])->assertForbidden();
        }
    }

    public function test_editor_can_add_update_and_confirm_removal_without_deleting_property(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'accommodation', 'email' => 'janilles@janilles.me']));
        $property = $this->property([]);
        $path = '/portal/accommodation/payment-schedule';
        $entryPath = "$path/{$property->id}";
        $data = [
            'property_manager_name' => 'Test Manager',
            'property_manager_phone' => '0215550100',
            'property_manager_email' => 'manager@example.com',
            'pm_payment_schedule' => 'Every Friday',
        ];

        $this->postJson($path, ['property_id' => $property->id])->assertUnprocessable();
        $this->post($path, ['property_id' => $property->id, ...$data])->assertRedirect($path);
        $this->assertDatabaseHas('accommodation_properties', ['id' => $property->id, ...$data]);
        $this->postJson($path, ['property_id' => $property->id, ...$data])->assertUnprocessable();

        $version = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $this->patchJson($entryPath, ['version' => $version, 'pm_payment_schedule' => 'Invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('pm_payment_schedule');
        $this->patch($entryPath, ['version' => $version, 'property_manager_email' => 'updated@example.com'])
            ->assertRedirect($path);
        $data['property_manager_email'] = 'updated@example.com';
        $this->assertDatabaseHas('accommodation_properties', ['id' => $property->id, ...$data]);
        $this->deleteJson($entryPath, ['version' => $version, 'confirmed' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('version');

        $version = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $this->deleteJson($entryPath, ['version' => $version])
            ->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->assertDatabaseHas('accommodation_properties', ['id' => $property->id, ...$data]);
        $this->delete($entryPath, ['version' => $version, 'confirmed' => true])->assertRedirect($path);
        $this->assertDatabaseHas('accommodation_properties', [
            'id' => $property->id, 'address' => $property->address, 'is_active' => true,
            ...array_fill_keys(array_keys($data), null),
        ]);
        $this->get($path)->assertInertia(fn (AssertInertia $page) => $page
            ->has('properties', 0)
            ->where('availableProperties.0.id', $property->id));
    }

    public function test_email_correction_targets_archibald_property_and_preserves_later_edits(): void
    {
        $oldEmail = 'ls3.newage@harcourts.co.nz';
        $property = $this->property([
            'code' => '#09', 'address' => '7/122 Archibald Road Kelston Auckland New Zealand 0602',
            'property_manager_email' => $oldEmail, 'pm_payment_schedule' => 'Every Tuesday',
        ]);
        $other = $this->property(['property_manager_email' => $oldEmail]);
        $migration = require database_path('migrations/2026_12_03_140000_correct_archibald_property_manager_email.php');

        $migration->up();
        $this->assertSame('rentals3.newage@harcourts.co.nz', $property->refresh()->property_manager_email);
        $this->assertSame('Every Tuesday', $property->pm_payment_schedule);
        $this->assertSame($oldEmail, $other->refresh()->property_manager_email);
        $property->update(['property_manager_email' => 'later@example.com']);
        $migration->up();
        $migration->down();
        $this->assertSame('later@example.com', $property->refresh()->property_manager_email);
    }

    private function property(array $overrides): Property
    {
        return Property::create(array_replace([
            'name' => 'Test House', 'rent_single' => 200, 'status' => 'available',
            'is_active' => true, 'total_rooms' => 4, 'code' => '15', 'address' => '15 Test Rd',
        ], $overrides));
    }
}
