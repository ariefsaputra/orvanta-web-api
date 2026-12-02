<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $events = $this->resource->relationLoaded('events')
            ? $this->events
            : collect();
        $latestPunch = $events
            ->whereIn('event_type', ['clocked_in', 'clocked_out'])
            ->sortByDesc('occurred_at')
            ->first();

        return [
            'id' => $this->id,
            'work_date' => $this->work_date->toDateString(),
            'timezone' => $this->timezone,
            'status' => $this->status,
            'default_configuration_id' => $this->attendance_default_configuration_id,
            'clocked_in_at' => $this->clocked_in_at?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'clocked_out_at' => $this->clocked_out_at?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'arrival_status' => $this->arrival_status,
            'departure_status' => $this->departure_status,
            'core_hours_covered' => $this->core_hours_covered,
            'late_minutes' => $this->late_minutes,
            'early_departure_minutes' => $this->early_departure_minutes,
            'worked_minutes' => $this->worked_minutes,
            'unpaid_break_minutes' => $this->unpaid_break_minutes,
            'work_location' => [
                'id' => $this->workLocation?->getKey(),
                'name' => $this->workLocation?->name,
            ],
            'shift' => [
                'id' => $this->shift?->getKey(),
                'code' => $this->shift?->code,
                'name' => $this->shift?->name,
            ],
            'selfie' => [
                'available' => $latestPunch?->photo !== null,
                'event_id' => $latestPunch?->id,
                'download_url' => $latestPunch?->photo !== null
                    ? route('attendance.photo', [
                        'record' => $this->id,
                        'event' => $latestPunch->id,
                    ])
                    : null,
            ],
            'location_validation' => [
                'result' => $latestPunch?->geofence_result,
                'distance_meters' => $latestPunch?->distance_meters,
            ],
        ];
    }
}
