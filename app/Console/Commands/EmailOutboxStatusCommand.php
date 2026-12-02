<?php

namespace App\Console\Commands;

use App\Models\EmailOutbox;
use App\Services\Authentication\EmailOutboxQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class EmailOutboxStatusCommand extends Command
{
    protected $signature = 'email-outbox:status {--limit=20 : Maximum failed records to display}';

    protected $description = 'Inspect email outbox counts and sanitized failure codes';

    public function handle(EmailOutboxQueue $queue): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);

        if (! is_int($limit)
            || $limit < 1
            || $limit > (int) config('email_outbox.max_batch_size')) {
            $this->error('The limit must be a positive integer within the configured maximum batch size.');

            return self::FAILURE;
        }

        $counts = EmailOutbox::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->orderBy('status')
            ->get();

        $this->table(['Status', 'Count'], $counts->map(
            fn (EmailOutbox $event): array => [$event->status, $event->total],
        ));

        $now = now();
        $queuedStaleSeconds = (int) config('email_outbox.queued_stale_seconds');

        if ($queuedStaleSeconds < 1) {
            $this->error('The configured stale queue threshold must be positive.');

            return self::FAILURE;
        }

        $duePending = EmailOutbox::query()
            ->where('status', EmailOutbox::STATUS_PENDING)
            ->where('available_at', '<=', $now);
        $oldestPending = (clone $duePending)->min('available_at');
        $agedQueued = EmailOutbox::query()
            ->where('status', EmailOutbox::STATUS_QUEUED)
            ->where(function ($query) use ($now, $queuedStaleSeconds): void {
                $query->whereNull('queued_at')
                    ->orWhere('queued_at', '<=', $now->copy()->subSeconds($queuedStaleSeconds));
            })
            ->count();
        $expiredLeases = EmailOutbox::query()
            ->where('status', EmailOutbox::STATUS_PROCESSING)
            ->where(function ($query) use ($now): void {
                $query->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<=', $now);
            })
            ->count();

        $this->line('Due pending: '.(clone $duePending)->count());
        $this->line('Oldest due pending: '.($oldestPending ?? 'none'));
        $this->line("Aged queued (>{$queuedStaleSeconds}s): {$agedQueued}");
        $this->line("Expired leases: {$expiredLeases}");
        $this->line('Queue jobs: '.$queue->connection()->size());

        $failed = EmailOutbox::query()
            ->where('status', EmailOutbox::STATUS_FAILED)
            ->orderByDesc('failed_at')
            ->limit($limit)
            ->get(['id', 'last_error_stage', 'last_error_code', 'failed_at']);

        $this->table(['Outbox ID', 'Stage', 'Error code', 'Failed at'], $failed->map(
            fn (EmailOutbox $event): array => [
                $event->getKey(),
                $event->last_error_stage,
                $event->last_error_code,
                $event->failed_at?->toIso8601String(),
            ],
        ));

        return self::SUCCESS;
    }
}
