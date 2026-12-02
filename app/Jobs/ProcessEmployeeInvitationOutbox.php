<?php

namespace App\Jobs;

use App\Services\Authentication\EmployeeInvitationOutboxDeliveryService;
use Illuminate\Contracts\Queue\ShouldQueue;

class ProcessEmployeeInvitationOutbox implements ShouldQueue
{
    public function __construct(public readonly string $outboxId) {}

    public function handle(EmployeeInvitationOutboxDeliveryService $delivery): void
    {
        $delivery->deliver($this->outboxId);
    }
}
