<?php

namespace App\Console\Commands;

use App\Services\Authentication\EmployeeInvitationOutboxRecoveryService;
use Illuminate\Console\Command;

class RecoverEmployeeInvitationOutboxCommand extends Command
{
    protected $signature = 'employee-invitation-outbox:recover {--limit=100 : Maximum records to recover}';

    protected $description = 'Recover stale invitation queue records and expired outbox leases';

    public function handle(EmployeeInvitationOutboxRecoveryService $recovery): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);

        if (! is_int($limit)
            || $limit < 1
            || $limit > (int) config('employee_invitations.max_batch_size')) {
            $this->error('The limit must be a positive integer within the configured maximum batch size.');

            return self::FAILURE;
        }

        $result = $recovery->recover($limit);
        $this->info("Requeued: {$result['requeued']}; failed: {$result['failed']}.");

        return self::SUCCESS;
    }
}
