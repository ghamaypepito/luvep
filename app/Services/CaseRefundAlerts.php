<?php

namespace App\Services;

use App\Mail\CaseRefundClientUpdate;
use App\Mail\CaseRefundRequestedMail;
use App\Models\CasePaymentRefund;
use App\Models\CaseRefundClientEmail;
use App\Models\User;
use App\Notifications\CaseRefundRequested;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CaseRefundAlerts
{
    public function deliverClient(CaseRefundClientEmail $update): void
    {
        if (! config('refund_notifications.enabled')) {
            return;
        }

        $claimed = CaseRefundClientEmail::whereKey($update->id)->where('status', 'pending')->update(['status' => 'sending']);
        if (! $claimed) {
            return;
        }

        try {
            $update->loadMissing('refund.invoice.lead');
            $address = trim((string) $update->refund->invoice->lead?->email);
            if (! $update->recipient || strcasecmp($update->recipient, $address) !== 0) {
                $update->update(['status' => 'unavailable']);
                Log::warning('Refund client email recipient unavailable or changed', ['email_id' => $update->id]);

                return;
            }

            $mail = Mail::to($update->recipient);
            if ($update->event === 'approved') {
                $cc = collect([config('refund_notifications.to'), ...config('refund_notifications.cc')])
                    ->filter(fn (string $email) => strcasecmp($email, $update->recipient) !== 0)
                    ->unique(fn (string $email) => strtolower($email))->values()->all();
                $mail->cc($cc);
            }
            $message = $mail->send(new CaseRefundClientUpdate($update));
            $update->update(['status' => $message ? 'sent' : 'review']);
            if (! $message) {
                Log::warning('Refund client email was not acknowledged', ['email_id' => $update->id]);
            }
        } catch (Throwable $error) {
            $update->update(['status' => 'review']);
            Log::warning('Refund client email requires delivery review', ['email_id' => $update->id, 'error' => $error::class]);
        }
    }

    public function deliver(CasePaymentRefund $refund): void
    {
        if (! config('refund_notifications.enabled')) {
            return;
        }

        $refund->loadMissing(['invoice.lead', 'requester', 'approver']);
        $lead = $refund->invoice->lead;
        $reference = $lead->lead_id ?: 'Case #'.$lead->id;
        $path = "/admin/refund-requests?refund={$refund->id}";
        $recipient = config('refund_notifications.to');

        try {
            DB::transaction(function () use ($refund, $recipient, $reference, $path) {
                $locked = CasePaymentRefund::whereKey($refund->id)->lockForUpdate()->first();
                if ($locked?->portal_alert_status !== 'pending') {
                    return;
                }

                $dev = User::where('is_active', true)->whereRaw('LOWER(email) = ?', [strtolower($recipient)])->first();
                if (! $dev) {
                    $locked->forceFill(['portal_alert_status' => 'unavailable'])->save();
                    Log::warning('Refund portal notification recipient unavailable', ['refund_id' => $refund->id]);

                    return;
                }

                $dev->notifyNow(new CaseRefundRequested($reference, $path));
                $locked->forceFill(['portal_alert_status' => 'sent'])->save();
            });
        } catch (Throwable $error) {
            // The notification and status are atomic. The dispatcher can retry this channel.
            Log::warning('Refund portal notification failed', ['refund_id' => $refund->id, 'error' => $error::class]);
        }

        // Claim before calling the transport. A crash or ambiguous result requires review.
        $claimed = CasePaymentRefund::whereKey($refund->id)->where('email_alert_status', 'pending')
            ->update(['email_alert_status' => 'sending']);
        if (! $claimed) {
            return;
        }

        try {
            $message = Mail::to($recipient)->cc(config('refund_notifications.cc'))
                ->send(new CaseRefundRequestedMail($refund, $reference, url($path)));
            CasePaymentRefund::whereKey($refund->id)->update(['email_alert_status' => $message ? 'sent' : 'review']);
            if (! $message) {
                Log::warning('Refund email was not acknowledged', ['refund_id' => $refund->id]);
            }
        } catch (Throwable $error) {
            CasePaymentRefund::whereKey($refund->id)->update(['email_alert_status' => 'review']);
            Log::warning('Refund email requires delivery review', ['refund_id' => $refund->id, 'error' => $error::class]);
        }
    }
}
