<?php

namespace Tests\Feature\EpAgent;

use App\Models\LeadTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PortalGuideTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private function start(string $role = 'education', string $portal = 'education'): string
    {
        Http::preventStrayRequests();
        $this->actor = User::factory()->create(['role' => $role, 'is_active' => true]);
        config(['ep_agent.enabled' => true, 'ep_agent.ui_enabled' => true, 'ep_agent.pilot_user_ids' => [$this->actor->id]]);
        $url = '/api/ep-agent/conversations';

        return $url.'/'.$this->actingAs($this->actor)->postJson($url, ['portal' => $portal])->assertCreated()->json('id');
    }

    private function ask(string $url, string $question): array
    {
        $message = $this->postJson($url.'/messages', ['content' => $question])->assertCreated()->json('id');
        $run = ['message_id' => $message, 'idempotency_key' => 'request-'.$message];
        $this->postJson($url.'/runs', $run)->assertCreated()->assertJsonPath('state', 'succeeded');
        $rows = $this->getJson($url)->assertOk()->json('messages');
        $answer = end($rows);
        $this->assertSame('assistant', $answer['role']);

        return $answer;
    }

    public function test_replies_are_local_scoped_and_reference_the_help_catalogue(): void
    {
        $url = $this->start();
        $answer = $this->ask($url, 'How do I prepare a study proposal?');
        $this->assertSame('/portal/education/leads/proposals-agreements', $answer['links'][0]['url']);
        $this->assertStringStartsWith('Education', $answer['links'][1]['label']);
        $this->assertStringStartsWith('https://docs.google.com/', $answer['links'][1]['url']);
        $intake = $this->ask($url, 'Where can I check student intakes?');
        $this->assertSame('/portal/education/students/intake-monitoring', $intake['links'][0]['url']);
        $unknown = $this->ask($url, 'zyxwv');
        $this->assertSame('/help-center', $unknown['links'][0]['url']);
        Http::assertNothingSent();
    }

    public function test_only_latest_question_can_run_and_retries_do_not_duplicate_answers(): void
    {
        $url = $this->start('immigration', 'immigration');
        $old = $this->postJson($url.'/messages', ['content' => 'First'])->assertCreated()->json('id');
        $id = $this->postJson($url.'/messages', ['content' => 'Where can I find an engagement?'])->assertCreated()->json('id');
        $this->postJson($url.'/runs', ['idempotency_key' => 'stale', 'message_id' => $old])->assertStatus(409);
        foreach (['first', 'retry'] as $key) {
            $this->postJson($url.'/runs', ['idempotency_key' => $key, 'message_id' => $id])->assertCreated()->assertJsonPath('state', 'succeeded');
        }
        $this->getJson($url)->assertJsonCount(3, 'messages')->assertJsonPath('messages.2.links.0.url', '/portal/immigration/cases/engagement');
        $this->assertDatabaseCount('ep_runs', 1);
        $this->assertDatabaseHas('ep_events', ['type' => 'guide_answered']);
        $this->deleteJson($url)->assertNoContent();
        $this->postJson($url.'/runs', ['idempotency_key' => 'retry', 'message_id' => $id])->assertStatus(409);
    }

    public function test_role_change_withdraws_admin_links_on_reread(): void
    {
        $url = $this->start('admin');
        $answer = $this->ask($url, 'System ticket analytics');
        $this->assertSame('/admin/system-tickets/analytics', $answer['links'][0]['url']);
        $this->actor->update(['role' => 'education']);
        $links = $this->getJson($url)->assertOk()->json('messages.1.links');
        foreach ($links as $link) {
            $this->assertFalse(str_starts_with($link['url'], '/admin/'));
        }
        config(['ep_agent.pilot_user_ids' => []]);
        $this->getJson($url)->assertForbidden();
    }

    public function test_suggestions_use_only_own_open_unsnoozed_work_in_the_current_portal(): void
    {
        $url = $this->start();
        $other = User::factory()->create();
        $base = ['title' => 'Private customer', 'created_by' => $this->actor->id, 'department' => 'education',
            'assignee_id' => $this->actor->id, 'due_at' => now()->subDays(2), 'priority' => 'urgent'];
        foreach ([['department' => 'immigration'], ['completed' => true], ['snoozed_until' => now()->addHour()], ['assignee_id' => $other->id]] as $excluded) {
            LeadTask::create($excluded + $base);
        }
        $this->assertStringContainsString('No open', $this->ask($url, 'What should I work on today?')['content']);
        LeadTask::create(['due_at' => now()->addDay()] + $base);
        $chosen = LeadTask::create(['title' => 'Confirm intake', 'priority' => 'normal', 'assignee_id' => $other->id, 'additional_assignee_ids' => [$this->actor->id]] + $base);
        $reply = $this->ask($url, 'Suggest my next task');
        $this->assertStringContainsString('normal-priority', $reply['content']);
        $this->assertStringContainsString('overdue', $reply['content']);
        $this->assertStringNotContainsString('Private customer', json_encode($reply));
        $this->assertStringContainsString('Confirm intake', $reply['content']);
        $this->assertStringNotContainsString('Confirm intake', DB::table('ep_messages')->find($reply['id'])->content);
        $chosen->update(['additional_assignee_ids' => []]);
        $this->getJson($url)->assertOk()->assertDontSee('Confirm intake')->assertSee('no longer in your open queue');
        Http::assertNothingSent();
    }

    public function test_workflow_destinations_are_registered_get_routes(): void
    {
        $pages = require resource_path('help/workflows.php');
        $invalid = [];
        foreach (['education', 'immigration'] as $portal) {
            foreach (array_keys($pages[$portal] + $pages['common'] + $pages['admin']) as $key) {
                $path = str_starts_with($key, '/') ? $key : "/portal/{$portal}/{$key}";
                try {
                    $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));
                    if ($route->isFallback || $route->parameterNames()) {
                        $invalid[] = $path.' → '.$route->uri();
                    }
                } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                    $invalid[] = $path;
                }
            }
        }
        $this->assertSame([], $invalid);
    }

    public function test_published_guidance_is_admin_only_and_withdrawn_when_unpublished(): void
    {
        $url = $this->start('admin');
        $ticket = \App\Models\SystemTicket::create([
            'title' => 'Confidential', 'description' => 'Private request', 'department' => 'education',
            'submitted_by' => $this->actor->id, 'documentation_title' => 'Proposal submission',
            'documentation_body' => 'Check the fee first.', 'documentation_published_at' => now(),
        ]);
        $answer = $this->ask($url, 'proposal');
        $this->assertSame('Check the fee first.', $answer['article']['excerpt']);
        $this->assertStringNotContainsString('Private request', json_encode($answer));
        $this->actor->update(['role' => 'education']);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('messages.1.article');
        $this->actor->update(['role' => 'admin']);
        $ticket->update(['documentation_published_at' => null]);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('messages.1.article');
    }

    private function enableCompany(): void
    {
        config(['ep_agent.paid_enabled' => true, 'services.openai.api_key' => 'fake-key']);
    }

    public function test_company_ai_is_explicit_metered_and_excludes_private_history_and_task_data(): void
    {
        $url = $this->start('admin');
        $this->postJson($url.'/messages', ['content' => 'Private note 456'])->assertCreated();
        LeadTask::create(['title' => 'Confidential task', 'created_by' => $this->actor->id, 'department' => 'education',
            'assignee_id' => $this->actor->id, 'due_at' => now()->subDay()]);
        $answer = $this->ask($url, 'Suggest my next task');
        $this->assertStringContainsString('Confidential task', $answer['content']);
        $request = ['reply_id' => $answer['id'], 'share_question' => true];
        $this->assertArrayNotHasKey('can_explain', $answer);
        $this->postJson($url.'/explain', $request)->assertConflict();
        $this->freezeTime();
        $this->enableCompany();
        $this->postJson($url.'/explain', ['reply_id' => $answer['id']])->assertUnprocessable();
        Http::assertNothingSent();
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([
            'status' => 'completed', 'model' => 'gpt-5.4-mini-2026-03-17',
            'usage' => ['input_tokens' => 200, 'input_tokens_details' => ['cached_tokens' => 100], 'output_tokens' => 10],
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Check the board.']]]],
        ])]);
        $this->postJson($url.'/explain', $request)->assertNoContent();
        $this->postJson($url.'/explain', $request)->assertConflict();
        $this->getJson($url)->assertJsonPath('messages.2.draft', 'Check the board.')->assertDontSee('fake-key');
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['store'] === false && $r['max_output_tokens'] === 512
            && str_contains($r['input'], 'Suggest my next task') && ! str_contains($r['input'], 'Private note')
            && ! str_contains($r['input'], 'Confidential task') && ! str_contains($r['input'], 'docs.google.com'));
        $this->assertDatabaseHas('ep_budget_accounts', ['limit_micros' => 10000000,
            'starts_at' => now(), 'ends_at' => now()->addDays(30), 'spent_micros' => 128, 'held_micros' => 0]);
        $this->assertDatabaseHas('ep_usage_reservations', ['state' => 'reconciled', 'input_tokens' => 100, 'cached_read_tokens' => 100]);
    }

    public function test_authorization_and_budget_block_before_dispatch_and_uncertain_calls_are_never_repeated(): void
    {
        $url = $this->start('admin');
        $this->enableCompany();
        $account = DB::table('ep_budget_accounts')->insertGetId([
            'currency' => 'USD', 'pilot_key' => 'luvep-openai-admin-pilot', 'starts_at' => now()->subMinute(),
            'ends_at' => now()->addDay(), 'limit_micros' => 9999,
        ]);
        $reply = $this->ask($url, 'Where are reports?');
        $request = ['reply_id' => $reply['id'], 'share_question' => true];
        $this->postJson($url.'/explain', $request)->assertConflict();
        DB::table('ep_budget_accounts')->where('id', $account)->update(['limit_micros' => 100000]);
        $this->actor->update(['is_active' => false]);
        $this->postJson($url.'/explain', $request)->assertForbidden();
        $this->actor->update(['is_active' => true]);
        $this->actingAs($this->actor->fresh());
        Http::assertNothingSent();
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(['error' => 'private provider error'], 502)]);
        $this->postJson($url.'/explain', $request)->assertStatus(503)->assertDontSee('private provider error');
        $this->postJson($url.'/explain', $request)->assertConflict();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('ep_usage_reservations', ['state' => 'uncertain']);
        $this->assertDatabaseHas('ep_budget_accounts', ['id' => $account, 'held_micros' => 10000]);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('messages.1.draft');
    }

    public function test_pilot_cannot_renew_or_charge_nonadmins(): void
    {
        $this->enableCompany();
        $url = $this->start();
        $reply = $this->ask($url, 'Reports');
        $this->postJson($url.'/explain', ['reply_id' => $reply['id'], 'share_question' => true])->assertForbidden();
        $this->assertDatabaseCount('ep_budget_accounts', 0);
        DB::table('ep_budget_accounts')->insert([
            'currency' => 'USD', 'pilot_key' => 'luvep-openai-admin-pilot', 'starts_at' => now()->subDays(31),
            'ends_at' => now()->subDay(), 'limit_micros' => 10000000,
        ]);
        $url = $this->start('admin');
        $reply = $this->ask($url, 'Reports');
        $this->postJson($url.'/explain', ['reply_id' => $reply['id'], 'share_question' => true])->assertConflict();
        $this->assertDatabaseCount('ep_budget_accounts', 1);
        $this->assertDatabaseCount('ep_usage_reservations', 0);
        Http::assertNothingSent();
    }
}
