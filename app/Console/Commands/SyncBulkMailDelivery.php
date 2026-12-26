<?php

namespace App\Console\Commands;

use App\Models\MessageLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

class SyncBulkMailDelivery extends Command
{
    protected $signature = 'campaigns:sync-email-delivery';

    protected $description = 'Reconcile recent Bulk Mail recipient statuses with Brevo transactional events';

    public function handle(): int
    {
        $key = config('services.brevo.sms_key');
        $transport = Mail::mailer()->getSymfonyTransport();
        if (! $key || ! $transport instanceof EsmtpTransport
            || ! in_array(strtolower($transport->getStream()->getHost()), ['smtp-relay.brevo.com', 'smtp-relay.sendinblue.com'], true)) {
            return self::SUCCESS;
        }

        $eligible = MessageLog::query()->whereNotNull('campaign_id')->where('channel', 'email')
            ->whereNotNull('provider_message_id')->where('sent_at', '>=', now()->subDays(14))
            ->whereIn('status', ['sent', 'deferred']);
        if (! $eligible->exists()) {
            return self::SUCCESS;
        }

        $client = Http::withHeaders(['api-key' => $key])->acceptJson()->timeout(15);
        $pageSize = 1000;
        for ($offset = 0; $offset < 5000; $offset += $pageSize) {
            try {
                $response = $client->get('https://api.brevo.com/v3/smtp/statistics/events', [
                    'days' => 2, 'limit' => $pageSize, 'offset' => $offset, 'sort' => 'desc',
                ]);
            } catch (\Illuminate\Http\Client\ConnectionException) {
                $this->warn('Brevo event lookup was unavailable. Delivery states will be checked again.');
                return self::FAILURE;
            }

            if (! $response->successful() || ! is_array($events = $response->json('events'))) {
                $this->warn("Brevo event lookup returned HTTP {$response->status()}. Existing delivery states were retained.");
                return self::FAILURE;
            }

            foreach (array_chunk($events, 200) as $chunk) {
                $ids = collect($chunk)->pluck('messageId')->filter()->map(fn ($id) => trim($id, '<>'))->unique();
                $logs = (clone $eligible)->whereIn('provider_message_id', $ids->flatMap(fn ($id) => [$id, "<{$id}>"])->all())
                    ->get()->groupBy(fn (MessageLog $log) => trim($log->provider_message_id, '<>'));

                foreach ($chunk as $event) {
                    $status = match (strtolower((string) ($event['event'] ?? ''))) {
                        'delivered' => 'delivered',
                        'deferred', 'softbounce', 'softbounces' => 'deferred',
                        'blocked', 'invalid', 'invalidemail' => 'blocked',
                        'hardbounce', 'hardbounces' => 'bounced',
                        'error' => 'failed',
                        default => null,
                    };
                    if ($status === null) {
                        continue;
                    }
                    foreach ($logs->get(trim($event['messageId'] ?? '', '<>'), []) as $log) {
                        if (strcasecmp($log->recipient_address, $event['email'] ?? '') !== 0) {
                            continue;
                        }
                        // Only advance unresolved rows. Repeated imports and stale defer events cannot overwrite a final result.
                        (clone $eligible)->whereKey($log->id)->update([
                            'status' => $status,
                            'error_message' => match ($status) {
                                'deferred' => 'The provider deferred delivery. Check the provider log for retry status.',
                                'blocked', 'bounced', 'failed' => 'The provider reported a delivery failure. Check its event log before retrying.',
                                default => null,
                            },
                        ]);
                    }
                }
            }

            if (count($events) < $pageSize) {
                break;
            }
        }

        return self::SUCCESS;
    }
}
