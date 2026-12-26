<?php

namespace App\Services\Accommodation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class AgreementMailAvailability
{
    public function isOutOfCredits(): bool
    {
        $mailer = config('mail.mailers.'.config('mail.default'), []);
        $host = strtolower($mailer['host'] ?? '');
        $username = $mailer['username'] ?? null;
        $apiKey = config('services.brevo.sms_key');
        if (($mailer['transport'] ?? null) !== 'smtp' || ! $username || ! $apiKey
            || ! (str_ends_with($host, '.brevo.com') || str_ends_with($host, '.sendinblue.com'))) {
            return false;
        }

        return Cache::remember('accommodation-signing-mail-credits:'.hash('sha256', $username), 30, function () use ($username, $apiKey) {
            try {
                $account = Http::acceptJson()->withHeaders(['api-key' => $apiKey])
                    ->connectTimeout(1)->timeout(2)->get('https://api.brevo.com/v3/account');
            } catch (ConnectionException) {
                return false;
            }

            $relayUser = $account->json('relay.data.userName');
            if (! $account->successful() || ! is_string($relayUser) || strcasecmp($relayUser, $username) !== 0) {
                return false;
            }

            $plans = collect($account->json('plan', []))->filter(fn ($plan) =>
                ($plan['creditsType'] ?? null) === 'sendLimit' && ($plan['type'] ?? null) !== 'sms'
            );

            return $plans->isNotEmpty()
                && $plans->every(fn ($plan) => is_numeric($plan['credits'] ?? null) && $plan['credits'] <= 0);
        });
    }
}
