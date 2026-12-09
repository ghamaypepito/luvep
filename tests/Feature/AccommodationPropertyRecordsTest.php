<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyHealthyHomesDocument;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AccommodationPropertyRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_upload_and_open_a_private_document_only_for_the_matching_property(): void
    {
        Storage::fake(PropertyHealthyHomesDocument::DISK);
        $property = $this->property('Property A');
        $other = $this->property('Property B');
        $base = $this->detailsUrl($property);

        $this->getJson($base)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'sales']))->getJson($base)->assertForbidden();
        $staff = User::factory()->create(['role' => 'accommodation']);
        $this->actingAs($staff)->get($base)
            ->assertOk()->assertJsonCount(0, 'documents')
            ->assertJsonPath('reviewStatuses.awaiting_documents', 'Awaiting documents');
        $this->get('/portal/accommodation/properties/'.$property->id)->assertInertia(
            fn (AssertableInertia $page) => $page->component('portal/accommodation/PropertyDetail')
                ->where('canViewPropertyRecords', true)
                ->missing('documents')->missing('reviews')->missing('safety')
        );

        $this->postJson($base.'/documents', [
            'category' => 'assessment_report',
            'file' => UploadedFile::fake()->create('report.html', 1, 'text/html'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');

        $bytes = "%PDF-1.4\n% synthetic report\n";
        $document = $this->postJson($base.'/documents', [
            'category' => 'assessment_report',
            'file' => UploadedFile::fake()->createWithContent('Healthy Homes assessment.pdf', $bytes),
        ])->assertCreated()->assertJsonMissingPath('path')->json();

        $stored = PropertyHealthyHomesDocument::sole();
        $this->assertSame($staff->id, $stored->uploaded_by);
        $this->assertSame($bytes, Storage::disk(PropertyHealthyHomesDocument::DISK)->get($stored->path));
        $this->getJson($base)->assertOk()->assertJsonPath('documents.0.name', 'Healthy Homes assessment.pdf')
            ->assertJsonMissingPath('documents.0.path');
        $open = $this->get($base.'/documents/'.$document['id'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('inline;', $open->headers->get('Content-Disposition'));
        $this->assertSame($bytes, $open->streamedContent());
        $this->get($this->detailsUrl($other).'/documents/'.$document['id'])->assertNotFound();

        $this->actingAs(User::factory()->create(['role' => 'sales']))
            ->get($base.'/documents/'.$document['id'])->assertForbidden();
    }

    public function test_safety_records_and_review_history_are_property_scoped_and_stale_writes_are_rejected(): void
    {
        $property = $this->property('Property A');
        $other = $this->property('Property B');
        $base = $this->detailsUrl($property);
        $staff = User::factory()->create(['role' => 'accommodation', 'name' => 'Test Reviewer']);
        $this->actingAs($staff);
        $on = now('Pacific/Auckland')->toDateString();

        foreach (['smoke_alarm_check', 'reported_hazard', 'inspection', 'repair'] as $category) {
            $this->postJson($base.'/safety', [
                'category' => $category, 'recorded_on' => $on, 'title' => 'Test safety note', 'details' => 'Synthetic details.',
            ])->assertCreated()->assertJsonPath('recorded_on', $on);
        }

        $awaiting = $this->postJson($base.'/reviews', ['review_id' => null, 'status' => 'awaiting_documents'])->assertCreated()->json();
        $ready = $this->postJson($base.'/reviews', ['review_id' => $awaiting['id'], 'status' => 'ready_for_review'])->assertCreated()->json();
        $this->postJson($base.'/reviews', [
            'review_id' => $ready['id'], 'status' => 'follow_up_required', 'checked_on' => $on,
        ])->assertUnprocessable()->assertJsonValidationErrors('follow_up');

        $followUp = $this->postJson($base.'/reviews', [
            'review_id' => $ready['id'], 'status' => 'follow_up_required', 'checked_on' => $on,
            'follow_up' => 'Obtain the signed compliance statement.',
        ])->assertCreated()->assertJsonPath('staff_name', 'Test Reviewer')->json();
        $this->postJson($base.'/reviews', [
            'review_id' => $followUp['id'], 'status' => 'reviewed', 'checked_on' => $on,
            'follow_up' => 'Still waiting for the statement.',
        ])->assertUnprocessable()->assertJsonValidationErrors('follow_up');
        $this->postJson($base.'/reviews', [
            'review_id' => $followUp['id'], 'status' => 'reviewed',
        ])->assertUnprocessable()->assertJsonValidationErrors('checked_on');
        $this->postJson($base.'/reviews', [
            'review_id' => $ready['id'], 'status' => 'reviewed', 'checked_on' => $on,
        ])->assertUnprocessable()->assertJsonValidationErrors('review_id');
        $this->postJson($base.'/reviews', [
            'review_id' => $followUp['id'], 'status' => 'reviewed', 'checked_on' => $on,
        ])->assertCreated()->assertJsonPath('checked_on', $on);

        $this->getJson($base)->assertJsonCount(4, 'safety')->assertJsonCount(4, 'reviews')
            ->assertJsonPath('reviews.0.status', 'reviewed')
            ->assertJsonPath('reviews.1.follow_up', 'Obtain the signed compliance statement.');
        $this->getJson($this->detailsUrl($other))->assertJsonCount(0, 'safety')->assertJsonCount(0, 'reviews');
        $this->assertSame(3, $property->fresh()->total_rooms);
    }

    public function test_compliance_records_survive_property_archive_and_prevent_permanent_deletion(): void
    {
        $disk = Storage::fake(PropertyHealthyHomesDocument::DISK);
        $this->actingAs(User::factory()->create(['role' => 'accommodation']));
        $records = [
            'documents' => [
                'category' => 'assessment_report',
                'file' => UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.4\n% synthetic\n"),
            ],
            'safety' => [
                'category' => 'inspection', 'recorded_on' => now('Pacific/Auckland')->toDateString(),
                'title' => 'Inspection', 'details' => 'Synthetic record.',
            ],
            'reviews' => ['review_id' => null, 'status' => 'awaiting_documents'],
        ];

        foreach ($records as $section => $data) {
            $property = $this->property($section);
            $base = "/portal/accommodation/properties/{$property->id}";
            $this->postJson($this->detailsUrl($property)."/{$section}", $data)->assertCreated();
            $this->delete($base)->assertSessionHas('error', 'This property has compliance records. Archive it to preserve those records.');

            try {
                DB::transaction(fn () => Property::whereKey($property->id)->delete());
                $this->fail("A direct delete must preserve {$section} records.");
            } catch (QueryException $e) {
                $this->assertSame('23000', $e->errorInfo[0]);
            }

            $this->patch($base.'/archive')->assertSessionHas('success', 'Property archived.');
            $this->assertFalse($property->fresh()->is_active);
            $this->getJson($this->detailsUrl($property))->assertOk()->assertJsonCount(1, $section);
        }

        $disk->assertExists(PropertyHealthyHomesDocument::sole()->path);
    }

    private function property(string $name): Property
    {
        return Property::create([
            'name' => $name, 'status' => 'available', 'rental_mode' => 'per_room',
            'room_type' => 'single', 'bed_type' => 'single', 'bathroom_type' => 'shared',
            'rent_single' => 200, 'total_rooms' => 3, 'is_active' => true,
        ]);
    }

    private function detailsUrl(Property $property): string
    {
        return "/portal/accommodation/properties/{$property->id}/details";
    }
}
