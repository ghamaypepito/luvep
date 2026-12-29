<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class CaseRefundRequested extends Notification
{
    public function __construct(private string $caseReference, private string $caseUrl) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Refund request submitted',
            'body' => "Review the refund request for {$this->caseReference} in Verification.",
            'link' => $this->caseUrl,
        ];
    }
}
