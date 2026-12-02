<?php

namespace App\Services\Authentication;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Support\Facades\Notification;
use LogicException;

class EmailVerificationDelivery
{
    public function send(User $user): void
    {
        $mailer = (string) config('mail.default');

        if ($this->usesTransport($mailer, 'log')) {
            throw new LogicException('Email verification delivery cannot use a log mailer.');
        }

        if (config('app.env') === 'production' && $this->usesTransport($mailer, 'array')) {
            throw new LogicException('The array mailer cannot be used for production email delivery.');
        }

        if ($this->usesTransport($mailer, 'smtp')) {
            $smtpTimeout = (int) config('mail.mailers.smtp.timeout');
            $workerTimeout = (int) config('email_outbox.worker_timeout_seconds');

            if ($smtpTimeout < 1 || $smtpTimeout >= $workerTimeout) {
                throw new LogicException('SMTP I/O timeout must be positive and shorter than the worker timeout.');
            }
        }

        Notification::sendNow($user, new VerifyEmailNotification);
    }

    private function usesTransport(string $mailer, string $transport, array $seen = []): bool
    {
        if (in_array($mailer, $seen, true)) {
            return false;
        }

        $seen[] = $mailer;
        $configuration = config("mail.mailers.{$mailer}", []);

        if (($configuration['transport'] ?? null) === $transport) {
            return true;
        }

        foreach ($configuration['mailers'] ?? [] as $fallback) {
            if ($this->usesTransport((string) $fallback, $transport, $seen)) {
                return true;
            }
        }

        return false;
    }
}
