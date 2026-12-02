<?php

namespace App\Console\Commands;

use App\Services\Authentication\EmailOutboxDispatcher;
use Illuminate\Console\Command;

class DispatchEmailOutboxCommand extends Command
{
    protected $signature = 'email-outbox:dispatch {--limit= : Maximum records to dispatch}';

    protected $description = 'Dispatch eligible email outbox records to the database queue';

    public function handle(EmailOutboxDispatcher $dispatcher): int
    {
        $limit = $this->option('limit') === null
            ? (int) config('email_outbox.dispatch.batch_size')
            : filter_var($this->option('limit'), FILTER_VALIDATE_INT);

        if (! is_int($limit)
            || $limit < 1
            || $limit > (int) config('email_outbox.max_batch_size')) {
            $this->error('The limit must be a positive integer within the configured maximum batch size.');

            return self::FAILURE;
        }

        $result = $dispatcher->dispatch($limit);
        $this->info("Dispatched: {$result['dispatched']}; failed: {$result['failed']}.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
