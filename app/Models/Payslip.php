<?php

namespace App\Models;

use Database\Factories\PayslipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'tenant_id', 'employee_id', 'period', 'employment_end_date', 'status', 'version',
    'employee_snapshot', 'source_snapshot', 'allowances', 'deductions', 'base_amount',
    'gross_amount', 'deduction_amount', 'net_amount', 'created_by_user_id', 'published_by_user_id', 'published_at',
])]
class Payslip extends Model
{
    /** @use HasFactory<PayslipFactory> */
    use HasFactory, HasUuids;

    protected function casts(): array
    {
        return [
            'period' => 'date', 'employment_end_date' => 'date', 'version' => 'integer',
            'employee_snapshot' => 'array', 'source_snapshot' => 'array',
            'allowances' => 'array', 'deductions' => 'array',
            'base_amount' => 'decimal:2', 'gross_amount' => 'decimal:2',
            'deduction_amount' => 'decimal:2', 'net_amount' => 'decimal:2',
            'created_by_user_id' => 'integer', 'published_by_user_id' => 'integer', 'published_at' => 'immutable_datetime',
        ];
    }
}
