<?php

namespace App\Services\Authentication;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeInvitationEvent;
use App\Models\EmployeeInvitationOutbox;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

class EmployeeInvitationOutboxWriter
{
    public function createDelivery(
        EmployeeInvitation $invitation,
        string $deliveryKind,
        ?User $actor,
    ): EmployeeInvitationOutbox {
        $this->assertTransaction();

        $event = EmployeeInvitationEvent::query()->create([
            'tenant_id' => $invitation->tenant_id,
            'employee_id' => $invitation->employee_id,
            'invitation_id' => $invitation->getKey(),
            'actor_user_id' => $actor?->getKey(),
            'event_type' => 'delivery_intent',
            'delivery_kind' => $deliveryKind,
            'token_version' => $invitation->token_version,
            'occurred_at' => now(),
        ]);

        return EmployeeInvitationOutbox::query()->create([
            'tenant_id' => $invitation->tenant_id,
            'invitation_id' => $invitation->getKey(),
            'delivery_version' => $invitation->token_version,
            'delivery_kind' => $deliveryKind,
            'status' => EmployeeInvitationOutbox::STATUS_PENDING,
            'attempts' => 0,
            'dispatch_attempts' => 0,
            'available_at' => $event->occurred_at,
        ]);
    }

    /**
     * @param  array<string, scalar|null>|null  $context
     */
    public function record(
        Employee $employee,
        ?EmployeeInvitation $invitation,
        ?User $actor,
        string $eventType,
        ?array $context = null,
    ): EmployeeInvitationEvent {
        $this->assertTransaction();

        return EmployeeInvitationEvent::query()->create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->getKey(),
            'invitation_id' => $invitation?->getKey(),
            'actor_user_id' => $actor?->getKey(),
            'event_type' => $eventType,
            'token_version' => $invitation?->token_version,
            'occurred_at' => now(),
            'context' => $context,
        ]);
    }

    private function assertTransaction(): void
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Employee invitation audit writes require a transaction.');
        }
    }
}
