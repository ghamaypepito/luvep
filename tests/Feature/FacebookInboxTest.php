<?php

namespace Tests\Feature;

use App\Services\ZernioService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FacebookInboxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.zernio.profile_id' => 'p1', 'services.zernio.api_key' => 'test', 'services.zernio.base_url' => 'https://zernio.com/api/v1']);
        Http::preventStrayRequests();
    }

    public function test_empty_list_retries_only_connected_page(): void
    {
        Http::fakeSequence()->push(['data' => []])->push(['accounts' => [['_id' => 'fb1', 'platform' => 'facebook']]])->push(['data' => [['id' => 'one', 'accountId' => 'fb1'], ['id' => 'two', 'accountId' => 'other']]]);
        $result = (new ZernioService)->listConversations();
        $this->assertSame(['one'], array_column($result['conversations'], 'id'));
        Http::assertSent(fn ($r) => $r['profileId'] === 'p1' && ($r->data()['accountId'] ?? null) === 'fb1');
    }

    public function test_partial_error_keeps_threads(): void
    {
        Http::fakeSequence()->push(['data' => [['id' => 'one']], 'meta' => ['failedAccounts' => [['platform' => 'facebook']]]]);
        $result = (new ZernioService)->listConversations();
        $this->assertNotEmpty($result['warning']);
        $this->assertCount(1, $result['conversations']);
    }
}
