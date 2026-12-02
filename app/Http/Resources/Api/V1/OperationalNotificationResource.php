<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OperationalNotificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'event_type' => $this->event_type, 'subject_id' => $this->subject_id,
            'details' => $this->details, 'read_at' => $this->read_at, 'created_at' => $this->created_at,
        ];
    }
}
