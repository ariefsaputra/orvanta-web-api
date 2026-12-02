<?php

namespace App\Jobs;

use App\Services\Authentication\EmailOutboxDeliveryService;
use Illuminate\Contracts\Queue\ShouldQueue;

class ProcessEmailOutbox implements ShouldQueue
{
    public function __construct(public readonly string $outboxId) {}

    public function handle(EmailOutboxDeliveryService $delivery): void
    {
        $delivery->deliver($this->outboxId);
    }
}
