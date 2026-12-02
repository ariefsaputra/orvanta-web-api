<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CurrentEmployeeProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Employee $employee */
        $employee = $this->resource;

        return [
            'id' => (string) $employee->getKey(),
            'employee_number' => $employee->employee_number,
            'display_name' => $employee->display_name
                ?: trim($employee->first_name.' '.$employee->last_name),
            'status' => $employee->status,
            'join_date' => $employee->join_date?->toDateString(),
        ];
    }
}
