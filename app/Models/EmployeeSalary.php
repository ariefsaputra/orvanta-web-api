<?php

namespace App\Models;

use Database\Factories\EmployeeSalaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['tenant_id', 'employee_id', 'effective_date', 'revision', 'monthly_amount', 'created_by_user_id'])]
class EmployeeSalary extends Model
{
    /** @use HasFactory<EmployeeSalaryFactory> */
    use HasFactory, HasUuids;

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'revision' => 'integer',
            'monthly_amount' => 'decimal:2',
            'created_by_user_id' => 'integer',
        ];
    }
}
