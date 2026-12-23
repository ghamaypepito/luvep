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
            'title' => 'Refund request pending',
            'body' => "A refund request for {$this->caseReference} has been approved and is awaiting transfer.",
            'link' => $this->caseUrl,
        ];
    }
}
