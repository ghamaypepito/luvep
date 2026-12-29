<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HighLevelStaffRemovalTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private array $locations = [GhlConnection::LOCATION];
    private int $deletes = 0;
    private int $updates = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'staff-test'])->withHeader('X-CSRF-TOKEN', 'staff-test');
        $this->mock(UnifiedCrmConnection::class, function ($mock) {
            $mock->shouldReceive('staffToken')->andReturn('fake');
            $mock->shouldReceive('companyId')->andReturn('test-company');
        });
        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $this->staff = User::factory()->create([
            'role' => 'sales', 'is_active' => true, 'highlevel_access' => true,
            'highlevel_user_id' => 'staff1', 'highlevel_sync_status' => 'active',
        ]);
        Http::fake(function ($request) {
            $profile = [
                'id' => 'staff1', 'email' => $this->staff->email, 'companyId' => 'test-company',
                'roles' => ['type' => 'account', 'role' => 'user', 'locationIds' => $this->locations],
            ];
            if (str_contains($request->url(), '/users/search?')) {
                return Http::response(['users' => in_array(GhlConnection::LOCATION, $this->locations) ? [$profile] : []]);
            }
            if ($request->url() !== 'https://services.leadconnectorhq.com/users/staff1') {
                return Http::response([], 400);
            }
            if ($request->method() === 'DELETE') {
                $this->deletes++;
                return Http::response(['succeeded' => true]);
            }
            if ($request->method() === 'PUT') {
                $this->updates++;
                $this->locations = $request['locationIds'];
            }
            return Http::response($profile);
        });
    }

    private function disable(): string
    {
        $url = '/admin/users/'.$this->staff->id;
        $this->post($url.'/toggle-active', ['action' => 'disable', 'expected' => 'active'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($this->staff->refresh()->is_active);
        $this->assertSame(0, $this->deletes);
        return $url;
    }

    public function test_multi_location_removes_only_luvep(): void
    {
        $this->locations[] = 'other';
        $this->disable();
        $this->assertSame(['other'], $this->locations);
        $this->assertSame(1, $this->updates);
        $this->assertSame('revoked', $this->staff->highlevel_sync_status);
    }

    public function test_last_location_requires_confirmation_and_verification(): void
    {
        $url = $this->disable();
        $this->assertSame('removal_required', $this->staff->highlevel_sync_status);
        $this->assertSame(0, $this->updates);
        $data = ['email' => $this->staff->email, 'remoteId' => 'staff1'];
        $this->postJson($url.'/highlevel-delete', $data)->assertUnprocessable();
        $this->assertSame(0, $this->deletes);
        $data['confirm'] = true;
        $this->post($url.'/highlevel-delete', $data)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->deletes);
        $this->post($url.'/highlevel-delete', $data)->assertSessionHasErrors('user');
        $this->post($url.'/highlevel-sync');
        $this->assertSame('deletion_pending', $this->staff->refresh()->highlevel_sync_status);
        $this->locations = [];
        $this->post($url.'/highlevel-sync');
        $this->assertSame('revoked', $this->staff->refresh()->highlevel_sync_status);
        $this->assertFalse($this->staff->is_active);
        $this->assertSame(1, $this->deletes);
    }

    public function test_changed_membership_and_non_super_admin_cannot_delete(): void
    {
        $url = $this->disable();
        $data = ['email' => $this->staff->email, 'remoteId' => 'staff1', 'confirm' => true];
        $this->locations[] = 'new-location';
        $this->post($url.'/highlevel-delete', $data)->assertSessionHasErrors('user');
        $this->locations = [GhlConnection::LOCATION];
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->post($url.'/highlevel-delete', $data)->assertForbidden();
        $this->assertSame(0, $this->deletes);
    }

    public function test_old_confirmation_cannot_delete_reactivated_staff(): void
    {
        $url = $this->disable();
        $this->post($url.'/toggle-active', ['action' => 'activate', 'expected' => 'disabled'])
            ->assertSessionHasNoErrors();
        $this->post($url.'/highlevel-delete', [
            'email' => $this->staff->email, 'remoteId' => 'staff1', 'confirm' => true,
        ])->assertSessionHasErrors('user');
        $this->assertTrue($this->staff->refresh()->is_active);
        $this->assertSame(0, $this->deletes);
    }
}
