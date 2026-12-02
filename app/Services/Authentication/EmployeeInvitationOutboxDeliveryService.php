<?php

namespace App\Services\Authentication;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeInvitationOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class EmployeeInvitationOutboxDeliveryService
{
    public function __construct(
        private readonly EmployeeInvitationDelivery $delivery,
        private readonly EmployeeInvitationEmailDigest $emailDigest,
        private readonly EmailDeliveryFailureClassifier $failureClassifier,
        private readonly EmailOutboxQueue $queue,
        private readonly EmployeeInvitationOutboxWriter $writer,
    ) {}

    public function deliver(string $outboxId): void
    {
        $queue = $this->queue->connection();
        $workerTimeout = (int) config('employee_invitations.worker_timeout_seconds');
        $retryAfter = (int) ($queue->getConfig()['retry_after'] ?? 0);
        $leaseDuration = (int) config('employee_invitations.lease_seconds');

        if ($workerTimeout < 1 || $retryAfter <= $workerTimeout || $leaseDuration <= $retryAfter) {
            throw new \RuntimeException(
                'Invitation outbox requires worker timeout < queue retry_after < lease duration.',
            );
        }

        $claim = $this->claim($outboxId);

        if ($claim === null) {
            return;
        }

        [$leaseToken, $invitation, $email] = $claim;

        try {
            $this->delivery->send($invitation, $email);
        } catch (Throwable $exception) {
            $this->recordFailure($outboxId, $leaseToken, $this->failureClassifier->classify($exception));

            return;
        }

        $updated = EmployeeInvitationOutbox::query()
            ->whereKey($outboxId)
            ->where('status', EmployeeInvitationOutbox::STATUS_PROCESSING)
            ->where('lease_token', $leaseToken)
            ->update([
                'status' => EmployeeInvitationOutbox::STATUS_PROCESSED,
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
            Log::warning('Employee invitation outbox completion lost lease ownership.', [
                'outbox_id' => $outboxId,
                'error_code' => 'stale_worker_completion',
            ]);
        }
    }

    /**
     * @return array{string, EmployeeInvitation, string}|null
     */
    private function claim(string $outboxId): ?array
    {
        $candidate = EmployeeInvitationOutbox::query()->whereKey($outboxId)->first();

        if ($candidate === null) {
            return null;
        }

        $invitationCandidate = EmployeeInvitation::query()
            ->where('tenant_id', $candidate->tenant_id)
            ->whereKey($candidate->invitation_id)
            ->first();

        if ($invitationCandidate === null) {
            return null;
        }

        return DB::transaction(function () use ($candidate, $invitationCandidate): ?array {
            $employee = Employee::withTrashed()
                ->where('tenant_id', $candidate->tenant_id)
                ->whereKey($invitationCandidate->employee_id)
                ->lockForUpdate()
                ->first();
            $invitation = EmployeeInvitation::query()
                ->where('tenant_id', $candidate->tenant_id)
                ->whereKey($invitationCandidate->getKey())
                ->lockForUpdate()
                ->first();
            $event = EmployeeInvitationOutbox::query()
                ->where('tenant_id', $candidate->tenant_id)
                ->whereKey($candidate->getKey())
                ->lockForUpdate()
                ->first();

            if ($event === null
                || in_array($event->status, [
                    EmployeeInvitationOutbox::STATUS_PROCESSED,
                    EmployeeInvitationOutbox::STATUS_FAILED,
                    EmployeeInvitationOutbox::STATUS_CANCELLED,
                ], true)) {
                return null;
            }

            if ($invitation === null || $employee === null) {
                $this->cancelClaimedEvent($event, 'invitation_or_employee_missing');

                return null;
            }

            if (! in_array($event->status, [
                EmployeeInvitationOutbox::STATUS_PENDING,
                EmployeeInvitationOutbox::STATUS_QUEUED,
                EmployeeInvitationOutbox::STATUS_PROCESSING,
            ], true)) {
                $event->forceFill([
                    'status' => EmployeeInvitationOutbox::STATUS_FAILED,
                    'failed_at' => now(),
                    'last_error_stage' => 'delivery',
                    'last_error_code' => 'invalid_outbox_status',
                    'error_summary' => 'Unsupported invitation outbox status encountered.',
                ])->save();
                Log::error('Employee invitation outbox event has an unsupported status.', [
                    'outbox_id' => $event->getKey(),
                    'error_code' => 'invalid_outbox_status',
                ]);

                return null;
            }

            $now = now();
            if ($event->status === EmployeeInvitationOutbox::STATUS_PROCESSING
                && $event->lease_expires_at !== null
                && $event->lease_expires_at->isFuture()) {
                return null;
            }

            if ($event->available_at->isFuture()) {
                return null;
            }

            if ($invitation->status !== EmployeeInvitation::STATUS_PENDING
                || $event->delivery_version !== $invitation->token_version) {
                $this->cancelClaimedEvent($event, 'invitation_superseded');

                return null;
            }

            if ($invitation->expires_at->isPast()) {
                $invitation->forceFill(['status' => EmployeeInvitation::STATUS_EXPIRED])->save();
                $this->cancelClaimedEvent($event, 'invitation_expired');
                $this->recordEvent($employee, $invitation, 'invitation_expired');

                return null;
            }

            if ($employee->deleted_at !== null
                || $employee->status !== 'active'
                || ! is_string($employee->email)
                || ! $this->emailDigest->matches(
                    $employee->email,
                    $invitation->recipient_email_hmac,
                    $invitation->digest_key_version,
                )) {
                $invitation->forceFill([
                    'status' => EmployeeInvitation::STATUS_CANCELLED,
                    'cancelled_at' => $now,
                ])->save();
                $this->cancelClaimedEvent($event, 'employee_no_longer_eligible');
                $this->recordEvent($employee, $invitation, 'invitation_invalidated');

                return null;
            }

            $maximumAttempts = $this->positiveInteger(
                (int) config('employee_invitations.max_attempts'),
                'maximum delivery attempts',
            );
            if ($event->attempts >= $maximumAttempts) {
                $event->forceFill([
                    'status' => EmployeeInvitationOutbox::STATUS_FAILED,
                    'failed_at' => $now,
                    'last_error_stage' => 'delivery',
                    'last_error_code' => 'delivery_attempts_exhausted',
                    'error_summary' => 'Maximum invitation delivery attempts reached.',
                    'queue_job_id' => null,
                ])->save();

                return null;
            }

            $leaseToken = (string) Str::uuid();
            $event->forceFill([
                'status' => EmployeeInvitationOutbox::STATUS_PROCESSING,
                'processing_started_at' => $now,
                'lease_expires_at' => $now->copy()->addSeconds(
                    $this->positiveInteger(
                        (int) config('employee_invitations.lease_seconds'),
                        'lease duration',
                    ),
                ),
                'lease_token' => $leaseToken,
                'attempts' => $event->attempts + 1,
            ])->save();

            return [$leaseToken, $invitation, $employee->email];
        });
    }

    private function cancel(string $outboxId, string $leaseToken, string $reason): void
    {
        EmployeeInvitationOutbox::query()
            ->whereKey($outboxId)
            ->where('status', EmployeeInvitationOutbox::STATUS_PROCESSING)
            ->where('lease_token', $leaseToken)
            ->update([
                'status' => EmployeeInvitationOutbox::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'queue_job_id' => null,
                'processing_started_at' => null,
                'lease_expires_at' => null,
                'lease_token' => null,
                'updated_at' => now(),
            ]);
    }

    private function cancelClaimedEvent(EmployeeInvitationOutbox $event, string $reason): void
    {
        $event->forceFill([
            'status' => EmployeeInvitationOutbox::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
            'queue_job_id' => null,
            'processing_started_at' => null,
            'lease_expires_at' => null,
            'lease_token' => null,
        ])->save();
    }

    private function recordEvent(Employee $employee, EmployeeInvitation $invitation, string $type): void
    {
        $this->writer->record($employee, $invitation, null, $type);
    }

    private function recordFailure(
        string $outboxId,
        string $leaseToken,
        EmailDeliveryFailure $failure,
    ): void {
        DB::transaction(function () use ($outboxId, $leaseToken, $failure): void {
            $event = EmployeeInvitationOutbox::query()
                ->whereKey($outboxId)
                ->where('status', EmployeeInvitationOutbox::STATUS_PROCESSING)
                ->where('lease_token', $leaseToken)
                ->lockForUpdate()
                ->first();

            if ($event === null) {
                Log::warning('Employee invitation outbox failure lost lease ownership.', [
                    'outbox_id' => $outboxId,
                    'error_code' => 'stale_worker_failure',
                ]);

                return;
            }

            $maximumAttempts = $this->positiveInteger(
                (int) config('employee_invitations.max_attempts'),
                'maximum delivery attempts',
            );
            $retry = $failure->retryable && $event->attempts < $maximumAttempts;

            $event->forceFill([
                'status' => $retry
                    ? EmployeeInvitationOutbox::STATUS_PENDING
                    : EmployeeInvitationOutbox::STATUS_FAILED,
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

            Log::log($retry ? 'warning' : 'error', 'Employee invitation delivery failed.', [
                'outbox_id' => $outboxId,
                'failure_category' => $failure->category,
                'error_code' => $failure->code,
                'retry_scheduled' => $retry,
                'attempts' => $event->attempts,
            ]);
        });
    }

    private function deliveryBackoff(int $attempts): int
    {
        $initial = $this->positiveInteger(
            (int) config('employee_invitations.backoff_initial_seconds'),
            'initial delivery backoff',
        );
        $maximum = $this->positiveInteger(
            (int) config('employee_invitations.backoff_max_seconds'),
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
            throw new \RuntimeException("Employee invitation outbox {$setting} must be a positive integer.");
        }

        return $value;
    }

    private function safeSummary(EmailDeliveryFailure $failure): string
    {
        return match ($failure->category) {
            'transient_provider' => 'Temporary mail provider failure; invitation retry scheduled.',
            'permanent_recipient' => 'Recipient address was rejected; invitation delivery stopped.',
            'configuration' => 'Mail delivery configuration was rejected; operator action required.',
            default => 'Internal invitation delivery processing failed.',
        };
    }
}
