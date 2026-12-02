<?php

namespace App\Console\Commands;

use App\Services\Authentication\EmailOutboxRetentionService;
use Illuminate\Console\Command;

class PruneEmailOutboxCommand extends Command
{
    protected $signature = 'email-outbox:prune
        {--limit= : Maximum terminal records to delete}
        {--force : Confirm this destructive operation}';

    protected $description = 'Manually prune eligible terminal email outbox records';

    public function handle(EmailOutboxRetentionService $retention): int
    {
        if (! config('email_outbox.retention.cleanup_enabled')) {
            $this->error('Outbox cleanup is disabled. Enable it only after retention policy approval.');

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            $this->error('This operation deletes data. Re-run with --force after reviewing the cutoff.');

            return self::FAILURE;
        }

        $limit = $this->option('limit') === null
            ? (int) config('email_outbox.retention.batch_size')
            : filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $retentionDays = (int) config('email_outbox.retention.terminal_days');

        if (! is_int($limit)
            || $limit < 1
            || $limit > (int) config('email_outbox.max_batch_size')
            || $retentionDays < 1) {
            $this->error('Limit and configured retention days must be positive integers.');

            return self::FAILURE;
        }

        $deleted = $retention->prune($limit, $retentionDays);
        $this->info("Deleted {$deleted} eligible terminal outbox records.");

        return self::SUCCESS;
    }
}
