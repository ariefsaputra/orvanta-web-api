<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $assignment = $this->whenLoaded('assignments', function () {
            $today = now()->toDateString();

            return $this->assignments->first(fn ($item) => $item->effective_from->toDateString() <= $today
                && ($item->effective_to === null || $item->effective_to->toDateString() >= $today));
        });

        return [
            'id' => $this->id,
            'employee_number' => $this->employee_number,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'display_name' => $this->display_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'birth_date' => $this->birth_date?->toDateString(),
            'gender' => $this->gender,
            'address' => $this->address,
            'has_profile_photo' => filled($this->profile_photo_path),
            'join_date' => $this->join_date?->toDateString(),
            'status' => $this->status,
            'current_assignment' => $assignment
                ? new EmployeeAssignmentResource($assignment)
                : null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
