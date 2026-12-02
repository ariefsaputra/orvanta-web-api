<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayslipResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'period' => $this->period->format('Y-m'), 'status' => $this->status, 'version' => $this->version,
            'employee_id' => $this->employee_id, 'employee' => $this->employee_snapshot, 'currency' => 'IDR',
            'employment_end_date' => $this->employment_end_date?->toDateString(),
            'total_workdays' => $this->source_snapshot['total_workdays'], 'paid_workdays' => $this->source_snapshot['paid_workdays'],
            'base_amount' => $this->base_amount, 'allowances' => $this->allowances,
            'gross_amount' => $this->gross_amount, 'deductions' => $this->deductions,
            'deduction_amount' => $this->deduction_amount, 'net_amount' => $this->net_amount,
            'published_at' => $this->published_at, 'created_at' => $this->created_at, 'updated_at' => $this->updated_at,
        ];
    }
}
