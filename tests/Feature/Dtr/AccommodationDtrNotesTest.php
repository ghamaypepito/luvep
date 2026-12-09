<?php

namespace Tests\Feature\Dtr;

use App\Models\DtrEntry;
use App\Models\DtrSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccommodationDtrNotesTest extends TestCase
{
    use RefreshDatabase;

    private const DTR = '/portal/accommodation/dtr';

    private function staff(string $role = 'accommodation'): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);
        DtrSetting::create(['user_id' => $user->id, 'timezone' => 'Pacific/Auckland', 'is_complete' => true]);

        return $user;
    }

    public function test_multiple_notes_round_trip_and_remain_with_the_locked_day(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-07 12:00 UTC')); // 8 December in Auckland
        $staff = $this->staff();
        $entry = DtrEntry::create([
            'user_id' => $staff->id, 'work_date' => '2026-12-08', 'remarks' => "Original remarks\n\nSecond paragraph",
            'time_in' => '09:00', 'tasks' => [['task' => 'Prepare inspection', 'status' => 'done']],
        ]);
        $payload = [
            'work_date' => '2026-12-08', 'request_id' => (string) Str::uuid(),
            'title' => 'Referral', 'body' => "First paragraph\n\nNext steps",
        ];
        $this->actingAs($staff)->postJson(self::DTR.'/notes', $payload)
            ->assertCreated()->assertJsonPath('body', $payload['body']);
        $this->postJson(self::DTR.'/notes', $payload)->assertOk()->assertJsonPath('title', 'Referral');
        $this->postJson(self::DTR.'/notes', [...$payload, 'request_id' => (string) Str::uuid(), 'title' => 'Inspection'])->assertCreated();
        $this->assertDatabaseCount('dtr_entry_notes', 2);
        $this->assertSame('09:00', $entry->fresh()->time_in);
        $this->assertEquals($entry->tasks, $entry->fresh()->tasks);

        $this->post('/dtr/entry', [
            'work_date' => '2026-12-08', 'remarks' => $entry->remarks, 'time_in' => '09:00', 'tasks' => $entry->tasks,
        ])->assertSessionHasNoErrors();
        $this->travel(1)->day();
        $this->get(self::DTR)->assertInertia(fn ($page) => $page
            ->where('today', '2026-12-09')
            ->where('entries.0.work_date', '2026-12-08')
            ->where('entries.0.remarks', $entry->remarks)
            ->has('entries.0.notes', 2)
            ->where('entries.0.notes.0.title', 'Referral')
            ->where('entries.0.notes.0.body', $payload['body'])
            ->where('entries.0.notes.1.title', 'Inspection'));
        $this->postJson(self::DTR.'/notes', [...$payload, 'request_id' => (string) Str::uuid()])->assertForbidden();
        $this->get('/portal/education/dtr')->assertInertia(fn ($page) => $page->missing('entries.0.notes'));
        $this->actingAs($this->staff())->get(self::DTR)->assertInertia(fn ($page) => $page->has('entries', 0));
    }

    public function test_first_note_can_create_a_day_and_only_eligible_staff_can_write(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 12:00 Pacific/Auckland'));
        $path = self::DTR.'/notes';
        $payload = [
            'work_date' => '2026-12-08', 'request_id' => (string) Str::uuid(), 'title' => 'Updates', 'body' => 'Follow up tomorrow',
        ];
        $this->postJson($path, $payload)->assertUnauthorized();
        $this->actingAs($this->staff('education'))->postJson($path, $payload)->assertForbidden();
        $staff = $this->staff();
        $this->actingAs($staff)->postJson($path, [...$payload, 'body' => '  '])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson($path, [...$payload, 'work_date' => '2026-12-09'])->assertForbidden();
        $this->postJson($path, $payload)->assertCreated();
        $entry = DtrEntry::sole();
        $this->assertSame($staff->id, $entry->user_id);
        $this->assertNull($entry->time_out);
        $this->assertNull($entry->remarks);
    }
}
