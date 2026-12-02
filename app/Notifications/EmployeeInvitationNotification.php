<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmployeeInvitationNotification extends Notification
{
    public function __construct(
        private readonly string $invitationUrl,
        private readonly \DateTimeInterface $expiresAt,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('You are invited to ORVANTA')
            ->line('You have been invited to access employee self-service.')
            ->line('This invitation expires at '.$this->expiresAt->format('Y-m-d H:i').' UTC.')
            ->action('Accept invitation', $this->invitationUrl)
            ->line('If you were not expecting this invitation, you can ignore this email.');
    }

    /**
     * @return array<string, never>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
