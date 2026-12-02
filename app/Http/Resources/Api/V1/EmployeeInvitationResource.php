<?php

namespace App\Http\Resources\Api\V1;

use App\Models\EmployeeInvitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeInvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var EmployeeInvitation $invitation */
        $invitation = $this->resource;

        return [
            'id' => (string) $invitation->getKey(),
            'employee_id' => (string) $invitation->employee_id,
            'status' => $invitation->status === EmployeeInvitation::STATUS_PENDING
                && $invitation->expires_at->isPast()
                    ? EmployeeInvitation::STATUS_EXPIRED
                    : $invitation->status,
            'expires_at' => $invitation->expires_at->toISOString(),
            'created_at' => $invitation->created_at?->toISOString(),
            'accepted_at' => $invitation->accepted_at?->toISOString(),
            'cancelled_at' => $invitation->cancelled_at?->toISOString(),
        ];
    }
}
