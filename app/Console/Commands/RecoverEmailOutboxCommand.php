<?php

namespace App\Console\Commands;

use App\Services\Authentication\EmailOutboxRecoveryService;
use Illuminate\Console\Command;

class RecoverEmailOutboxCommand extends Command
{
    protected $signature = 'email-outbox:recover {--limit=100 : Maximum records to recover}';

    protected $description = 'Recover stale queued records and expired email outbox leases';

    public function handle(EmailOutboxRecoveryService $recovery): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);

        if (! is_int($limit)
            || $limit < 1
            || $limit > (int) config('email_outbox.max_batch_size')) {
            $this->error('The limit must be a positive integer within the configured maximum batch size.');

            return self::FAILURE;
        }

        $result = $recovery->recover($limit);
        $this->info("Requeued: {$result['requeued']}; failed: {$result['failed']}.");

        return self::SUCCESS;
    }
}
