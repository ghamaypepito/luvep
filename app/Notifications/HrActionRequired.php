<?php

namespace App\Notifications;

use App\Models\HrEvent;
use App\Services\Hr\HrNotificationRecipients;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class HrActionRequired extends Notification
{
    public function __construct(public HrEvent $event) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toArray(object $notifiable): array
    {
        $recipients = app(HrNotificationRecipients::class);
        $link = $recipients->link($this->event, $notifiable);
        if (in_array($this->event->type, ['equipment.issued', 'equipment.acknowledgement_requested'], true)
            && $notifiable->id === $recipients->employee($this->event)?->user_id) {
            return ['title' => 'Equipment acknowledgement required', 'body' => 'Sign in to HR Space to review and sign for the equipment issued to you, or report a concern.', 'link' => $link.'?scope=mine'];
        }
        if ($this->event->type === 'equipment.concern_raised') {
            return ['title' => 'Equipment concern submitted', 'body' => 'Sign in to HR Space to review the equipment acknowledgement.', 'link' => $link];
        }

        return ['title' => 'Luvep HR update', 'body' => 'An HR record has been submitted or updated. Sign in to view the information available to you.', 'link' => $link];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->toArray($notifiable);

        return (new MailMessage)->subject($data['title'])->greeting('Hello '.$notifiable->name.',')->line($data['body'])->action('Open Luvep HR', $data['link'])->line('Access is limited to your assigned responsibilities.')->salutation('Luv, eP. · People & culture');
    }
}
