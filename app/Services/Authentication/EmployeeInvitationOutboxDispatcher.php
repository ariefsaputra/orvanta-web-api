<?php

namespace App\Services\Authentication;

use App\Jobs\ProcessEmployeeInvitationOutbox;
use App\Models\EmployeeInvitationOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class EmployeeInvitationOutboxDispatcher
{
    public function __construct(private readonly EmailOutboxQueue $queue) {}

    /**
     * @return array{dispatched: int, failed: int}
     */
    public function dispatch(int $limit): array
    {
        $limit = $this->positiveInteger($limit, 'dispatch limit');
        $maximumBatchSize = $this->positiveInteger(
            (int) config('employee_invitations.max_batch_size'),
            'maximum batch size',
        );

        if ($limit > $maximumBatchSize) {
            throw new RuntimeException('Invitation outbox dispatch limit exceeds the configured maximum batch size.');
        }

        $this->queue->connection();
        $dispatched = 0;
        $failed = 0;

        for ($index = 0; $index < $limit; $index++) {
            $candidateId = null;

            try {
                $id = DB::transaction(function () use (&$candidateId): ?string {
                    $event = EmployeeInvitationOutbox::query()
                        ->where('status', EmployeeInvitationOutbox::STATUS_PENDING)
                        ->where('available_at', '<=', now())
                        ->orderBy('available_at')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();

                    if ($event === null) {
                        return null;
                    }

                    $candidateId = (string) $event->getKey();
                    $queueJobId = $this->queue->connection()->push(
                        new ProcessEmployeeInvitationOutbox($candidateId),
                    );

                    if (! is_numeric($queueJobId) || (int) $queueJobId < 1) {
                        throw new RuntimeException('Invitation outbox queue did not return a valid database job ID.');
                    }

                    $event->forceFill([
                        'status' => EmployeeInvitationOutbox::STATUS_QUEUED,
                        'queued_at' => now(),
                        'queue_job_id' => (int) $queueJobId,
                        'dispatch_attempts' => min($event->dispatch_attempts + 1, 4294967295),
                        'last_error_stage' => null,
                        'last_error_code' => null,
                        'error_summary' => null,
                    ])->save();

                    return $candidateId;
                });
            } catch (Throwable $exception) {
                if ($candidateId === null) {
                    throw $exception;
                }

                $this->recordDispatchFailure($candidateId);
                $failed++;
                Log::warning('Employee invitation outbox dispatch failed.', [
                    'outbox_id' => $candidateId,
                    'error_code' => 'queue_dispatch_failed',
                ]);
                break;
            }

            if ($id === null) {
                break;
            }

            $dispatched++;
        }

        return ['dispatched' => $dispatched, 'failed' => $failed];
    }

    private function recordDispatchFailure(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $event = EmployeeInvitationOutbox::query()
                ->whereKey($id)
                ->where('status', EmployeeInvitationOutbox::STATUS_PENDING)
                ->lockForUpdate()
                ->first();

            if ($event === null) {
                return;
            }

            $attempts = min($event->dispatch_attempts + 1, 4294967295);
            $initial = $this->positiveInteger(
                (int) config('employee_invitations.dispatch.backoff_initial_seconds'),
                'dispatch initial backoff',
            );
            $maximum = $this->positiveInteger(
                (int) config('employee_invitations.dispatch.backoff_max_seconds'),
                'dispatch maximum backoff',
            );
            $delay = min($initial, $maximum);
            for ($index = 1; $index < $attempts && $delay < $maximum; $index++) {
                $delay = min($delay * 2, $maximum);
            }

            $event->forceFill([
                'dispatch_attempts' => $attempts,
                'available_at' => now()->addSeconds(random_int(0, $delay)),
                'last_error_stage' => 'dispatch',
                'last_error_code' => 'queue_dispatch_failed',
                'error_summary' => 'Database queue insertion failed; retry scheduled.',
            ])->save();
        });
    }

    private function positiveInteger(int $value, string $setting): int
    {
        if ($value < 1) {
            throw new RuntimeException("Employee invitation outbox {$setting} must be a positive integer.");
        }

        return $value;
    }
}
