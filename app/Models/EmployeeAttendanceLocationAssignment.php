<?php

namespace App\Models;

use Database\Factories\EmployeeAttendanceLocationAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'tenant_id',
    'employee_id',
    'work_location_id',
    'effective_from',
    'effective_to',
    'archived_at',
    'created_by_user_id',
])]
class EmployeeAttendanceLocationAssignment extends Model
{
    /** @use HasFactory<EmployeeAttendanceLocationAssignmentFactory> */
    use HasFactory, HasUuids;

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class);
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_to' => 'date',
            'archived_at' => 'immutable_datetime',
        ];
    }
}
