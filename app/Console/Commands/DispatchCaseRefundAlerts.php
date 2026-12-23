<?php

namespace App\Console\Commands;

use App\Models\CasePaymentRefund;
use App\Services\CaseRefundAlerts;
use Illuminate\Console\Command;

class DispatchCaseRefundAlerts extends Command
{
    protected $signature = 'refunds:dispatch-alerts
        {--retry-email= : Refund ID to requeue after confirming zero recipients received the email}
        {--confirmed-undelivered : Confirm provider records show no recipients received the email}
        {--retry-portal= : Refund ID to requeue after restoring the Dev portal account}';

    protected $description = 'Deliver refund alerts and requeue verified delivery failures';

    public function handle(CaseRefundAlerts $alerts): int
    {
        if (! config('refund_notifications.enabled')) {
            return self::SUCCESS;
        }

        if ($emailId = $this->option('retry-email')) {
            if (! $this->option('confirmed-undelivered')) {
                $this->error('Confirm zero deliveries in the provider records before requeuing.');

                return self::FAILURE;
            }

            CasePaymentRefund::whereKey($emailId)->where(function ($query) {
                $query->where('email_alert_status', 'review')
                    ->orWhere(fn ($query) => $query->where('email_alert_status', 'sending')->where('updated_at', '<', now()->subHour()));
            })->update(['email_alert_status' => 'pending']);
        }

        if ($portalId = $this->option('retry-portal')) {
            CasePaymentRefund::whereKey($portalId)->where('portal_alert_status', 'unavailable')->update(['portal_alert_status' => 'pending']);
        }

        CasePaymentRefund::query()
            ->where(fn ($query) => $query->where('email_alert_status', 'pending')->orWhere('portal_alert_status', 'pending'))
            ->limit(50)->orderBy('id')->get()->each(fn (CasePaymentRefund $refund) => $alerts->deliver($refund));

        return self::SUCCESS;
    }
}
