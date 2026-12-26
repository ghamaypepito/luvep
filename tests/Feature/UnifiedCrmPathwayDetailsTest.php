<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\User;
use App\Services\UnifiedCrmLeadActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnifiedCrmPathwayDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'local';
        Http::preventStrayRequests();
        $this->withSession(['_token' => 'test'])->withHeader('X-CSRF-TOKEN', 'test');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]));
    }

    public function test_existing_and_new_education_records_are_saved_under_the_same_lead(): void
    {
        $lead = Lead::create(['first_name' => 'Education', 'last_name' => 'Fixture']);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Fixture']);
        $plan = $lead->studyPlans()->create([
            'preferred_course' => 'Nursing', 'qualification_level' => 'Bachelor',
            'preferred_intake' => 'February', 'program_intakes' => [['program' => 'Nursing', 'intake' => 'February']],
        ]);
        $unrelated = $other->educationExps()->create(['level' => 'Diploma', 'institution' => 'Other Institute']);
        $actor = auth()->user()->name;
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/education-details';
        $initial = $this->getJson($path)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('studyPlans.0.id', $plan->id)
            ->assertJsonPath('studyPlans.0.linkedPrograms', true)
            ->assertJsonCount(0, 'educationHistory');

        $this->postJson($path, [
            'section' => 'educationHistory', 'recordId' => $unrelated->id,
            'educationVersion' => $initial->json('educationVersion'), 'fields' => ['institution' => 'Wrong lead'],
        ])->assertNotFound();
        $this->postJson($path, [
            'section' => 'studyPlans', 'recordId' => $plan->id,
            'educationVersion' => $initial->json('educationVersion'), 'fields' => ['preferred_course' => 'Renamed'],
        ])->assertUnprocessable()->assertJsonValidationErrors('fields.preferred_course');

        $updated = $this->postJson($path, [
            'section' => 'studyPlans', 'recordId' => $plan->id,
            'educationVersion' => $initial->json('educationVersion'), 'fields' => ['preferred_intake' => 'July'],
        ])->assertOk()->assertJsonPath('activity.title', 'Study plan updated')
            ->assertJsonPath('activity.recordName', 'Nursing')
            ->assertJsonPath('activity.educationRecord', ['section' => 'studyPlans', 'id' => $plan->id])
            ->assertJsonPath('activity.actor', $actor)
            ->assertJsonPath('activity.changes', [['field' => 'preferred_intake', 'label' => 'Preferred intake', 'old' => 'February', 'new' => 'July']]);
        $this->assertSame([['program' => 'Nursing', 'intake' => 'July']], $plan->fresh()->program_intakes);

        $fields = ['level' => 'Bachelor', 'institution' => 'Example Institute', 'start_date' => '2018-01-20', 'end_date' => '2021-12-01'];
        $this->postJson($path, [
            'section' => 'educationHistory', 'educationVersion' => $initial->json('educationVersion'), 'fields' => $fields,
        ])->assertConflict();
        $history = $this->postJson($path, [
            'section' => 'educationHistory', 'educationVersion' => $updated->json('educationVersion'), 'fields' => $fields,
        ])->assertOk()
            ->assertJsonPath('educationHistory.0.fields.institution', 'Example Institute')
            ->assertJsonPath('educationHistory.0.fields.end_date', '2021-12-01')
            ->assertJsonPath('activity.title', 'Education record added')
            ->assertJsonPath('activity.recordName', 'Bachelor · Example Institute')
            ->assertJsonPath('activity.recordAdded', true)
            ->assertJsonPath('activity.changes.1', ['field' => 'institution', 'label' => 'Institution', 'old' => null, 'new' => 'Example Institute']);
        $editedHistory = $this->postJson($path, [
            'section' => 'educationHistory', 'recordId' => $history->json('educationHistory.0.id'),
            'educationVersion' => $history->json('educationVersion'), 'fields' => ['institution' => 'New Institute'],
        ])->assertOk()->assertJsonPath('activity.title', 'Education record updated')
            ->assertJsonPath('activity.recordName', 'Bachelor · New Institute')
            ->assertJsonPath('activity.educationRecord', ['section' => 'educationHistory', 'id' => $history->json('educationHistory.0.id')])
            ->assertJsonPath('activity.actor', $actor)
            ->assertJsonPath('activity.changes', [['field' => 'institution', 'label' => 'Institution', 'old' => 'Example Institute', 'new' => 'New Institute']]);
        $newPlan = $this->postJson($path, [
            'section' => 'studyPlans', 'educationVersion' => $editedHistory->json('educationVersion'),
            'fields' => ['preferred_course' => 'Research', 'qualification_level' => 'Master'],
        ])->assertOk()->assertJsonCount(2, 'studyPlans')
            ->assertJsonPath('activity.title', 'Study plan added')
            ->assertJsonPath('activity.recordName', 'Research')
            ->assertJsonPath('activity.recordAdded', true)
            ->assertJsonPath('activity.changes.0', ['field' => 'preferred_course', 'label' => 'Preferred course', 'old' => null, 'new' => 'Research']);
        $this->postJson($path, [
            'section' => 'educationHistory', 'recordId' => $history->json('educationHistory.0.id'),
            'educationVersion' => $newPlan->json('educationVersion'), 'fields' => ['institution' => 'New Institute'],
        ])->assertOk()->assertJsonPath('activity', null);
        $this->postJson($path, [
            'section' => 'summary', 'educationVersion' => $newPlan->json('educationVersion'),
            'fields' => ['highest_qualification' => 'Bachelor', 'preferred_city_of_study' => 'Wellington'],
        ])->assertOk()->assertJsonPath('fields.highest_qualification', 'Bachelor');
        $this->assertSame('Wellington', $lead->refresh()->preferred_city_of_study);
        $this->assertSame('Other Institute', $unrelated->refresh()->institution);
        $this->assertSame(1, $lead->educationExps()->count());
        $this->assertSame(2, $lead->studyPlans()->count());

        $timeline = "leadActivity.{$lead->id}";
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath($timeline.'.1.recordName', 'Research')
            ->assertJsonPath($timeline.'.2.educationRecord.id', $history->json('educationHistory.0.id'))
            ->assertJsonPath($timeline.'.2.changes.0.old', 'Example Institute')
            ->assertJsonPath($timeline.'.3.recordAdded', true)
            ->assertJsonPath($timeline.'.4.actor', $actor);
        $restricted = app(UnifiedCrmLeadActivity::class)->history([$lead->id])[$lead->id];
        $this->assertArrayNotHasKey('recordName', $restricted[2]);
        $this->assertArrayNotHasKey('educationRecord', $restricted[2]);
        $this->assertSame([], $restricted[2]['changes']);
    }

    public function test_deleting_education_records_is_scoped_to_the_contact_and_requires_a_current_version(): void
    {
        $lead = Lead::create(['first_name' => 'Education', 'last_name' => 'Fixture']);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Fixture']);
        $plan = $lead->studyPlans()->create(['preferred_course' => 'Nursing', 'qualification_level' => 'Bachelor']);
        $record = $lead->educationExps()->create(['level' => 'Bachelor', 'institution' => 'Example Institute']);
        $unrelated = $other->educationExps()->create(['level' => 'Diploma', 'institution' => 'Other Institute']);
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/education-details';
        $version = $this->getJson($path)->assertOk()->json('educationVersion');
        $actorName = auth()->user()->name;
        ActivityLog::record('lead.crm_study_plan_deleted', ['entity_type' => Lead::class, 'entity_id' => $lead->id]);

        $this->postJson($path, [
            'section' => 'educationHistory', 'action' => 'delete', 'recordId' => $unrelated->id,
            'educationVersion' => $version,
        ])->assertNotFound();

        $deleted = $this->postJson($path, [
            'section' => 'studyPlans', 'action' => 'delete', 'recordId' => $plan->id,
            'educationVersion' => $version,
        ])->assertOk()->assertJsonCount(0, 'studyPlans')
            ->assertJsonCount(1, 'educationHistory')->assertJsonPath('activity.title', 'Study plan deleted')
            ->assertJsonPath('activity.text', 'Nursing')->assertJsonPath('activity.actor', $actorName)
            ->assertJsonPath('activity.recordDeleted', true);

        $this->postJson($path, [
            'section' => 'educationHistory', 'action' => 'delete', 'recordId' => $record->id,
            'educationVersion' => $version,
        ])->assertConflict();

        $this->postJson($path, [
            'section' => 'educationHistory', 'action' => 'delete', 'recordId' => $record->id,
            'educationVersion' => $deleted->json('educationVersion'),
        ])->assertOk()->assertJsonCount(0, 'educationHistory')
            ->assertJsonPath('activity.title', 'Education record deleted')
            ->assertJsonPath('activity.text', 'Bachelor · Example Institute')->assertJsonPath('activity.actor', $actorName);
        $this->assertNotNull($unrelated->fresh());

        $history = "leadActivity.{$lead->id}";
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath($history.'.0.text', 'Bachelor · Example Institute')
            ->assertJsonPath($history.'.0.actor', $actorName)
            ->assertJsonPath($history.'.1.text', 'Nursing')
            ->assertJsonPath($history.'.2.actor', $actorName)
            ->assertJsonMissingPath($history.'.2.text');

        $restrictedHistory = app(UnifiedCrmLeadActivity::class)->history([$lead->id]);
        $this->assertArrayNotHasKey('text', $restrictedHistory[$lead->id][0]);
        $this->assertSame($actorName, $restrictedHistory[$lead->id][0]['actor']);
    }

    public function test_legacy_education_activity_links_unique_records_and_follows_later_renames(): void
    {
        $lead = Lead::create(['first_name' => 'Education', 'last_name' => 'Fixture']);
        $other = Lead::create(['first_name' => 'Other', 'last_name' => 'Fixture']);
        $plan = $lead->studyPlans()->create(['preferred_course' => 'Nursing', 'qualification_level' => 'Bachelor']);
        $record = $lead->educationExps()->create(['level' => 'Diploma', 'institution' => 'Original Institute']);
        $other->educationExps()->create(['level' => 'Diploma', 'institution' => 'Original Institute']);
        foreach (range(1, 2) as $unused) {
            $lead->studyPlans()->create(['preferred_course' => 'Duplicate', 'qualification_level' => 'Bachelor']);
        }

        $legacy = function (string $action, string $name) use ($lead): string {
            $log = ActivityLog::record($action, [
                'entity_type' => Lead::class, 'entity_id' => $lead->id,
                'properties' => ['record_name' => $name],
            ]);

            return 'lead-activity-'.$log->id;
        };

        $oldPlan = $legacy('lead.crm_study_plan_updated', 'Nursing');
        $oldEducation = $legacy('lead.crm_education_record_added', 'Diploma · Original Institute');
        $ambiguous = $legacy('lead.crm_study_plan_added', 'Duplicate');
        $future = $legacy('lead.crm_study_plan_updated', 'Later Plan');
        $deleted = $legacy('lead.crm_study_plan_added', 'Reused Name');
        $legacy('lead.crm_study_plan_deleted', 'Reused Name');
        $this->travel(1)->minutes();
        $lead->studyPlans()->create(['preferred_course' => 'Later Plan', 'qualification_level' => 'Bachelor']);
        $lead->studyPlans()->create(['preferred_course' => 'Reused Name', 'qualification_level' => 'Bachelor']);

        $path = '/portal/unified-crm/contacts/'.$lead->id.'/education-details';
        $version = $this->getJson($path)->assertOk()->json('educationVersion');
        $this->postJson($path, [
            'section' => 'educationHistory', 'recordId' => $record->id, 'educationVersion' => $version,
            'fields' => ['institution' => 'Renamed Institute'],
        ])->assertOk();

        $timeline = collect($this->getJson('/portal/unified-crm/data')->assertOk()->json("leadActivity.{$lead->id}"))->keyBy('id');
        $this->assertSame(['section' => 'studyPlans', 'id' => $plan->id], $timeline[$oldPlan]['educationRecord']);
        $this->assertSame(['section' => 'educationHistory', 'id' => $record->id], $timeline[$oldEducation]['educationRecord']);
        foreach ([$ambiguous, $future, $deleted] as $id) {
            $this->assertArrayNotHasKey('educationRecord', $timeline[$id]);
        }
    }

    public function test_employment_and_finances_are_private_and_saved_on_the_lead(): void
    {
        $lead = Lead::create(['first_name' => 'Assessment', 'last_name' => 'Fixture']);
        $path = '/portal/unified-crm/contacts/'.$lead->id.'/employment-finances';
        $version = $this->getJson($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('version');

        $this->postJson($path, ['version' => $version, 'fields' => ['employment_type' => 'Employed']])
            ->assertUnprocessable()->assertJsonValidationErrors('fields.current_employer_name');
        $this->postJson($path, ['version' => $version, 'fields' => ['available_funds_nzd' => -1]])
            ->assertUnprocessable()->assertJsonValidationErrors('fields.available_funds_nzd');

        $saved = $this->postJson($path, ['version' => $version, 'fields' => [
            'employment_type' => 'Employed', 'current_employer_name' => 'Private employer fixture',
            'annual_income_nzd' => 78901.23, 'funding_source' => 'Self', 'bank_funds_evidence_provided' => true,
        ]])->assertOk()
            ->assertJsonPath('fields.annual_income_nzd', '78901.23')
            ->assertJsonPath('activity.title', 'Employment & finances updated')
            ->assertJsonPath('activity.changes', []);
        $this->assertSame('Private employer fixture', $lead->refresh()->current_employer_name);
        $this->assertTrue($lead->bank_funds_evidence_provided);

        $this->postJson($path, ['version' => $version, 'fields' => ['funding_source' => null]])->assertConflict();
        $this->getJson('/portal/unified-crm/data')->assertOk()
            ->assertJsonPath('people.0.version', $saved->json('version'))
            ->assertJsonPath('leadActivity.'.$lead->id.'.0.title', 'Employment & finances updated')
            ->assertDontSee('78901.23')
            ->assertDontSee('Private employer fixture');

        $this->actingAs(User::factory()->create(['role' => 'sales', 'is_active' => true]));
        $this->getJson($path)->assertForbidden();
        $this->postJson($path, [])->assertForbidden();
        $this->getJson('/portal/unified-crm/contacts/'.$lead->id.'/education-details')->assertForbidden();
    }
}
