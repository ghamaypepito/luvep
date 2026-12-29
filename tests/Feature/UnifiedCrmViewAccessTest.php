<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnifiedCrmViewAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_view_access_is_enforced_during_workspace_saves(): void
    {
        Http::fake();
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        [$owner, $staff] = User::factory()->count(2)->create(['role' => 'admin', 'is_active' => true]);
        $url = '/portal/unified-crm/data';
        $save = fn ($user, $views) => $this->actingAs($user)->postJson($url, [
            'revision' => DB::table('unified_crm_preview_state')->value('revision'),
            'changes' => [], 'state' => ['contactViews' => ['triage' => ['views' => $views]]],
        ]);
        $read = fn ($user) => $this->actingAs($user)->getJson($url)->assertOk()->json('state.contactViews.triage.views');
        $private = ['id' => 'a', 'access' => 'personal', 'ownerId' => $staff->id];
        $shared = ['id' => 'b', 'access' => 'shared', 'name' => 'Team', 'grid' => ['hiddenColumns' => ['source']]];
        $save($owner, [['id' => 'starter-contracts', 'access' => 'shared']])->assertUnprocessable();
        $save($owner, [$shared, $private])->assertOk();
        [$shared, $private] = $read($owner);
        $this->assertSame($owner->id, $private['ownerId']);
        $this->assertSame([$shared], $read($staff));
        $save($staff, [$shared, $private])->assertForbidden();
        $save($staff, [array_replace($shared, ['ownerId' => $staff->id])])->assertForbidden();
        $save($staff, [])->assertForbidden();
        $shared['grid']['hiddenColumns'] = ['phone'];
        $save($staff, [$shared])->assertOk();
        $this->assertSame([$shared, $private], $read($owner));
        $locked = array_replace($shared, ['access' => 'locked']);
        $save($staff, [$locked])->assertForbidden();
        $save($owner, [$locked, $private])->assertOk();
        $this->assertSame([$locked], $read($staff));
        $save($staff, [$shared])->assertForbidden();
        $save($staff, [array_replace($locked, ['grid' => []])])->assertForbidden();
        $save($owner, [array_replace($locked, ['name' => 'Edited']), $private])->assertForbidden();
        $save($owner, [$private])->assertForbidden();
        $save($owner, [$shared, $private])->assertOk();
        $shared['name'] = 'Team update';
        $save($staff, [$shared])->assertOk();
        $this->assertSame([$shared, $private], $read($owner));
    }
}
