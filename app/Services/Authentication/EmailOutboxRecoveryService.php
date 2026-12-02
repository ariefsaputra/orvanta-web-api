<?php

namespace App\Services\Authentication;

use App\Models\EmailOutbox;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EmailOutboxRecoveryService
{
    public function __construct(private readonly EmailOutboxQueue $queue) {}

    /**
     * @return array{requeued: int, failed: int}
     */
    public function recover(int $limit): array
    {
        $limit = $this->positiveInteger($limit, 'recovery limit');
        $maximumBatchSize = $this->positiveInteger(
            (int) config('email_outbox.max_batch_size'),
            'maximum batch size',
        );

        if ($limit > $maximumBatchSize) {
            throw new RuntimeException('Email outbox recovery limit exceeds the configured maximum batch size.');
        }

        $now = now();
        $staleQueuedBefore = $now->copy()->subSeconds(
            $this->positiveInteger(
                (int) config('email_outbox.queued_stale_seconds'),
                'stale queue threshold',
            ),
        );
        $maximumAttempts = $this->positiveInteger(
            (int) config('email_outbox.max_attempts'),
            'maximum delivery attempts',
        );
        $queueTable = $this->queue->table();
        $queueName = (string) config('email_outbox.queue');

        return DB::transaction(function () use (
            $limit,
            $now,
            $staleQueuedBefore,
            $maximumAttempts,
            $queueTable,
            $queueName,
        ): array {
            $events = EmailOutbox::query()
                ->where(function (Builder $query) use (
                    $now,
                    $staleQueuedBefore,
                    $queueTable,
                    $queueName,
                ): void {
                    $query->where(function (Builder $query) use ($now, $queueTable, $queueName): void {
                        $query->where('status', EmailOutbox::STATUS_PROCESSING)
                            ->where(function (Builder $query) use ($now): void {
                                $query->whereNull('lease_expires_at')
                                    ->orWhere('lease_expires_at', '<=', $now);
                            })
                            ->where(function (Builder $query) use ($queueTable, $queueName): void {
                                $this->whereQueueJobMissing($query, $queueTable, $queueName);
                            });
                    })->orWhere(function (Builder $query) use (
                        $staleQueuedBefore,
                        $queueTable,
                        $queueName,
                    ): void {
                        $query->where('status', EmailOutbox::STATUS_QUEUED)
                            ->where(function (Builder $query) use ($staleQueuedBefore): void {
                                $query->whereNull('queued_at')
                                    ->orWhere('queued_at', '<=', $staleQueuedBefore);
                            })
                            ->where(function (Builder $query) use ($queueTable, $queueName): void {
                                $this->whereQueueJobMissing($query, $queueTable, $queueName);
                            });
                    });
                })
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            $requeued = 0;
            $failed = 0;

            foreach ($events as $event) {
                $exhausted = $event->status === EmailOutbox::STATUS_PROCESSING
                    && $event->attempts >= $maximumAttempts;

                $event->forceFill([
                    'status' => $exhausted ? EmailOutbox::STATUS_FAILED : EmailOutbox::STATUS_PENDING,
                    'available_at' => $now,
                    'queued_at' => null,
                    'queue_job_id' => null,
                    'processing_started_at' => null,
                    'lease_expires_at' => null,
                    'lease_token' => null,
                    'failed_at' => $exhausted ? $now : null,
                    'last_error_stage' => $event->status === EmailOutbox::STATUS_PROCESSING ? 'delivery' : 'dispatch',
                    'last_error_code' => $exhausted
                        ? 'delivery_attempts_exhausted'
                        : ($event->status === EmailOutbox::STATUS_PROCESSING ? 'lease_expired' : 'queue_job_stale'),
                    'error_summary' => $exhausted
                        ? 'Maximum delivery attempts reached after worker lease expiry.'
                        : 'Outbox event recovered for dispatch.',
                ])->save();

                $exhausted ? $failed++ : $requeued++;
            }

            return ['requeued' => $requeued, 'failed' => $failed];
        });
    }

    private function whereQueueJobMissing(Builder $builder, string $table, string $queue): void
    {
        $builder->whereNull('queue_job_id')
            ->orWhereNotExists(function (QueryBuilder $query) use ($table, $queue): void {
                $query->selectRaw('1')
                    ->from($table.' as email_outbox_jobs')
                    ->whereColumn('email_outbox_jobs.id', 'email_outbox.queue_job_id')
                    ->where('email_outbox_jobs.queue', $queue);
            });
    }

    private function positiveInteger(int $value, string $setting): int
    {
        if ($value < 1) {
            throw new RuntimeException("Email outbox {$setting} must be a positive integer.");
        }

        return $value;
    }
}
