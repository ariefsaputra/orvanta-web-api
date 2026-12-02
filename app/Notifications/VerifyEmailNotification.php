<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\Authentication\EmailVerificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use LogicException;

class VerifyEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if (! $notifiable instanceof User) {
            throw new LogicException('Email verification notifications require a user.');
        }

        $url = app(EmailVerificationService::class)->verificationUrl($notifiable);

        return (new MailMessage)
            ->subject('Verify your ORVANTA email address')
            ->greeting('Verify your email address')
            ->line('Confirm that you own this email address to activate access to your account.')
            ->action('Verify email address', $url)
            ->line('This link expires in 60 minutes and can only be used once.');
    }
}
