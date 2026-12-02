<?php

namespace App\Models;

use Database\Factories\PayrollWorkdayVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['tenant_id', 'work_schedule_id', 'effective_date', 'revision', 'days', 'created_by_user_id'])]
class PayrollWorkdayVersion extends Model
{
    /** @use HasFactory<PayrollWorkdayVersionFactory> */
    use HasFactory, HasUuids;

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'revision' => 'integer',
            'days' => 'array',
            'created_by_user_id' => 'integer',
        ];
    }
}
