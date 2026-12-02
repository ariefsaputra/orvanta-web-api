<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationDeliveryIssueResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'employee_id' => $this->employee_id, 'event_type' => $this->event_type,
            'subject_id' => $this->subject_id, 'email_status' => $this->email_status,
            'error_code' => $this->email_error_code, 'created_at' => $this->created_at,
        ];
    }
}
