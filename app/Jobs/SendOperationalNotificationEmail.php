<?php

namespace App\Jobs;

use App\Models\OperationalNotification;
use App\Services\OperationalNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendOperationalNotificationEmail implements ShouldQueue
{
    public int $tries = 8;

    public int $timeout;

    public int $backoff = 60;

    public function __construct(public readonly string $notificationId)
    {
        $this->timeout = (int) config('email_outbox.worker_timeout_seconds');
    }

    public function handle(OperationalNotificationService $service): void
    {
        $service->deliverEmail($this->notificationId);
    }

    public function failed(?Throwable $exception): void
    {
        OperationalNotification::query()->whereKey($this->notificationId)->where('email_status', 'queued')
            ->update(['email_status' => 'failed', 'email_error_code' => 'email_delivery_failed']);
        Log::error('Operational notification email failed.', ['notification_id' => $this->notificationId, 'error_code' => 'email_delivery_failed']);
    }
}
