<?php

namespace App\Console\Commands;

use App\Services\Attendance\AttendancePhotoRecoveryService;
use Illuminate\Console\Command;

class RecoverAttendancePhotosCommand extends Command
{
    protected $signature = 'attendance-photos:recover {--limit=100 : Maximum intents to reconcile}';

    protected $description = 'Reconcile pending private attendance photo cleanup intents';

    public function handle(AttendancePhotoRecoveryService $recovery): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (! is_int($limit) || $limit < 1 || $limit > 1000) {
            $this->error('The limit must be between 1 and 1000.');

            return self::FAILURE;
        }

        $result = $recovery->recover($limit);
        $this->info("Processed: {$result['processed']}; failed: {$result['failed']}; busy: ".($result['busy'] ? 'yes' : 'no').'.');

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
