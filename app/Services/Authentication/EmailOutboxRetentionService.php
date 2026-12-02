<?php

namespace App\Services\Authentication;

use App\Models\EmailOutbox;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EmailOutboxRetentionService
{
    public function prune(int $limit, int $retentionDays): int
    {
        $maximumBatchSize = (int) config('email_outbox.max_batch_size');

        if ($limit < 1 || $limit > $maximumBatchSize || $retentionDays < 1) {
            throw new RuntimeException('Email outbox cleanup parameters are outside the configured bounds.');
        }

        $cutoff = now()->subDays($retentionDays);

        return DB::transaction(function () use ($limit, $cutoff): int {
            $events = EmailOutbox::query()
                ->whereNull('queue_job_id')
                ->whereNull('lease_token')
                ->whereNull('lease_expires_at')
                ->where(function (Builder $query) use ($cutoff): void {
                    $query->where(function (Builder $query) use ($cutoff): void {
                        $query->where('status', EmailOutbox::STATUS_PROCESSED)
                            ->where('processed_at', '<=', $cutoff);
                    })->orWhere(function (Builder $query) use ($cutoff): void {
                        $query->where('status', EmailOutbox::STATUS_CANCELLED)
                            ->where('cancelled_at', '<=', $cutoff);
                    })->orWhere(function (Builder $query) use ($cutoff): void {
                        $query->where('status', EmailOutbox::STATUS_FAILED)
                            ->where('failed_at', '<=', $cutoff);
                    });
                })
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get(['id']);

            if ($events->isEmpty()) {
                return 0;
            }

            return EmailOutbox::query()
                ->whereKey($events->modelKeys())
                ->whereNull('queue_job_id')
                ->whereNull('lease_token')
                ->whereNull('lease_expires_at')
                ->where(function (Builder $query) use ($cutoff): void {
                    $query->where(function (Builder $query) use ($cutoff): void {
                        $query->where('status', EmailOutbox::STATUS_PROCESSED)
                            ->where('processed_at', '<=', $cutoff);
                    })->orWhere(function (Builder $query) use ($cutoff): void {
                        $query->where('status', EmailOutbox::STATUS_CANCELLED)
                            ->where('cancelled_at', '<=', $cutoff);
                    })->orWhere(function (Builder $query) use ($cutoff): void {
                        $query->where('status', EmailOutbox::STATUS_FAILED)
                            ->where('failed_at', '<=', $cutoff);
                    });
                })
                ->delete();
        });
    }
}
