<?php

namespace App\Services\Authentication;

use App\Models\EmailOutbox;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class EmailOutboxDeliveryService
{
    public function __construct(
        private readonly EmailVerificationDelivery $delivery,
        private readonly EmailDeliveryFailureClassifier $failureClassifier,
        private readonly EmailOutboxQueue $queue,
    ) {}

    public function deliver(string $outboxId): void
    {
        $this->queue->connection();
        $claim = $this->claim($outboxId);

        if ($claim === null) {
            return;
        }

        [$leaseToken, $userId] = $claim;
        $user = User::query()->find($userId);

        if ($user === null) {
            $this->cancel($outboxId, $leaseToken, 'user_missing');

            return;
        }

        if ($user->hasVerifiedEmail()) {
            $this->cancel($outboxId, $leaseToken, 'user_verified');

            return;
        }

        try {
            $this->delivery->send($user);
        } catch (Throwable $exception) {
            $failure = $this->failureClassifier->classify($exception);
            $this->recordFailure($outboxId, $leaseToken, $failure);

            return;
        }

        $updated = EmailOutbox::query()
            ->whereKey($outboxId)
            ->where('status', EmailOutbox::STATUS_PROCESSING)
            ->where('lease_token', $leaseToken)
            ->update([
                'status' => EmailOutbox::STATUS_PROCESSED,
                'processed_at' => now(),
                'queue_job_id' => null,
                'processing_started_at' => null,
                'lease_expires_at' => null,
                'lease_token' => null,
                'last_error_stage' => null,
                'last_error_code' => null,
                'error_summary' => null,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            Log::warning('Email outbox completion lost lease ownership.', [
                'outbox_id' => $outboxId,
                'error_code' => 'stale_worker_completion',
            ]);
        }
    }

    /**
     * @return array{string, string}|null
     */
    private function claim(string $outboxId): ?array
    {
        return DB::transaction(function () use ($outboxId): ?array {
            $event = EmailOutbox::query()->whereKey($outboxId)->lockForUpdate()->first();

            if ($event === null
                || in_array($event->status, [
                    EmailOutbox::STATUS_PROCESSED,
                    EmailOutbox::STATUS_FAILED,
                    EmailOutbox::STATUS_CANCELLED,
                ], true)) {
                return null;
            }

            if (! in_array($event->status, [
                EmailOutbox::STATUS_PENDING,
                EmailOutbox::STATUS_QUEUED,
                EmailOutbox::STATUS_PROCESSING,
            ], true)) {
                $event->forceFill([
                    'status' => EmailOutbox::STATUS_FAILED,
                    'failed_at' => now(),
                    'queue_job_id' => null,
                    'processing_started_at' => null,
                    'lease_expires_at' => null,
                    'lease_token' => null,
                    'last_error_stage' => 'delivery',
                    'last_error_code' => 'invalid_outbox_status',
                    'error_summary' => 'Unsupported email outbox status encountered.',
                ])->save();
                Log::error('Email outbox event has an unsupported status.', [
                    'outbox_id' => $outboxId,
                    'error_code' => 'invalid_outbox_status',
                ]);

                return null;
            }

            $now = now();

            if ($event->status === EmailOutbox::STATUS_PROCESSING
                && $event->lease_expires_at !== null
                && $event->lease_expires_at->isFuture()) {
                return null;
            }

            if ($event->available_at->isFuture()) {
                return null;
            }

            $maximumAttempts = $this->positiveInteger(
                (int) config('email_outbox.max_attempts'),
                'maximum delivery attempts',
            );

            if ($event->attempts >= $maximumAttempts) {
                $this->markExhausted($event);

                return null;
            }

            $user = User::query()->find($event->user_id);

            if ($user === null || $user->hasVerifiedEmail()) {
                $event->forceFill([
                    'status' => EmailOutbox::STATUS_CANCELLED,
                    'cancelled_at' => $now,
                    'cancellation_reason' => $user === null ? 'user_missing' : 'user_verified',
                    'queue_job_id' => null,
                    'processing_started_at' => null,
                    'lease_expires_at' => null,
                    'lease_token' => null,
                ])->save();

                return null;
            }

            $leaseToken = (string) Str::uuid();
            $event->forceFill([
                'status' => EmailOutbox::STATUS_PROCESSING,
                'processing_started_at' => $now,
                'lease_expires_at' => $now->copy()->addSeconds(
                    $this->positiveInteger(
                        (int) config('email_outbox.lease_seconds'),
                        'lease duration',
                    ),
                ),
                'lease_token' => $leaseToken,
                'attempts' => $event->attempts + 1,
            ])->save();

            return [$leaseToken, (string) $user->getKey()];
        });
    }

    private function cancel(string $outboxId, string $leaseToken, string $reason): void
    {
        EmailOutbox::query()
            ->whereKey($outboxId)
            ->where('status', EmailOutbox::STATUS_PROCESSING)
            ->where('lease_token', $leaseToken)
            ->update([
                'status' => EmailOutbox::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'queue_job_id' => null,
                'processing_started_at' => null,
                'lease_expires_at' => null,
                'lease_token' => null,
                'updated_at' => now(),
            ]);
    }

    private function recordFailure(
        string $outboxId,
        string $leaseToken,
        EmailDeliveryFailure $failure,
    ): void {
        DB::transaction(function () use ($outboxId, $leaseToken, $failure): void {
            $event = EmailOutbox::query()
                ->whereKey($outboxId)
                ->where('status', EmailOutbox::STATUS_PROCESSING)
                ->where('lease_token', $leaseToken)
                ->lockForUpdate()
                ->first();

            if ($event === null) {
                Log::warning('Email outbox failure lost lease ownership.', [
                    'outbox_id' => $outboxId,
                    'error_code' => 'stale_worker_failure',
                ]);

                return;
            }

            $maximumAttempts = $this->positiveInteger(
                (int) config('email_outbox.max_attempts'),
                'maximum delivery attempts',
            );
            $retry = $failure->retryable && $event->attempts < $maximumAttempts;

            $event->forceFill([
                'status' => $retry ? EmailOutbox::STATUS_PENDING : EmailOutbox::STATUS_FAILED,
                'available_at' => $retry
                    ? now()->addSeconds($this->deliveryBackoff($event->attempts))
                    : $event->available_at,
                'failed_at' => $retry ? null : now(),
                'queue_job_id' => null,
                'processing_started_at' => null,
                'lease_expires_at' => null,
                'lease_token' => null,
                'last_error_stage' => 'delivery',
                'last_error_code' => $failure->code,
                'error_summary' => $this->safeSummary($failure),
            ])->save();

            Log::log($retry ? 'warning' : 'error', 'Email outbox delivery failed.', [
                'outbox_id' => $outboxId,
                'failure_category' => $failure->category,
                'error_code' => $failure->code,
                'retry_scheduled' => $retry,
                'attempts' => $event->attempts,
            ]);
        });
    }

    private function markExhausted(EmailOutbox $event): void
    {
        $event->forceFill([
            'status' => EmailOutbox::STATUS_FAILED,
            'failed_at' => now(),
            'queue_job_id' => null,
            'processing_started_at' => null,
            'lease_expires_at' => null,
            'lease_token' => null,
            'last_error_stage' => 'delivery',
            'last_error_code' => 'delivery_attempts_exhausted',
            'error_summary' => 'Maximum delivery attempts reached.',
        ])->save();
    }

    private function deliveryBackoff(int $attempts): int
    {
        $initial = $this->positiveInteger(
            (int) config('email_outbox.backoff_initial_seconds'),
            'initial delivery backoff',
        );
        $maximum = $this->positiveInteger(
            (int) config('email_outbox.backoff_max_seconds'),
            'maximum delivery backoff',
        );
        $delay = min($initial, $maximum);

        for ($index = 1; $index < $attempts && $delay < $maximum; $index++) {
            $delay = min($delay * 2, $maximum);
        }

        return random_int(0, $delay);
    }

    private function positiveInteger(int $value, string $setting): int
    {
        if ($value < 1) {
            throw new \RuntimeException("Email outbox {$setting} must be a positive integer.");
        }

        return $value;
    }

    private function safeSummary(EmailDeliveryFailure $failure): string
    {
        return match ($failure->category) {
            'transient_provider' => 'Temporary mail provider failure; delivery retry scheduled.',
            'permanent_recipient' => 'Recipient address was rejected; delivery stopped.',
            'configuration' => 'Mail delivery configuration was rejected; operator action required.',
            default => 'Internal email delivery processing failed.',
        };
    }
}
