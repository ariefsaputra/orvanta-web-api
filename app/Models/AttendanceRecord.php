<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'tenant_id',
    'employee_id',
    'work_date',
    'schedule_day_of_week',
    'status',
    'employee_assignment_id',
    'employee_schedule_assignment_id',
    'attendance_default_configuration_id',
    'work_schedule_id',
    'shift_id',
    'work_location_id',
    'timezone',
    'location_latitude',
    'location_longitude',
    'geofence_radius_meters',
    'shift_kind',
    'scheduled_start_at',
    'scheduled_end_at',
    'rule_snapshot',
    'clocked_in_at',
    'clocked_out_at',
    'arrival_status',
    'departure_status',
    'core_hours_covered',
    'late_minutes',
    'early_departure_minutes',
    'worked_minutes',
    'unpaid_break_minutes',
])]
class AttendanceRecord extends Model
{
    use HasUuids;

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<AttendanceShift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(AttendanceShift::class);
    }

    /**
     * @return BelongsTo<WorkLocation, $this>
     */
    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class);
    }

    /**
     * @return HasMany<AttendanceEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(AttendanceEvent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'rule_snapshot' => 'array',
            'scheduled_start_at' => 'immutable_datetime',
            'scheduled_end_at' => 'immutable_datetime',
            'clocked_in_at' => 'immutable_datetime',
            'clocked_out_at' => 'immutable_datetime',
            'location_latitude' => 'decimal:7',
            'location_longitude' => 'decimal:7',
            'geofence_radius_meters' => 'integer',
            'schedule_day_of_week' => 'integer',
            'late_minutes' => 'integer',
            'early_departure_minutes' => 'integer',
            'worked_minutes' => 'integer',
            'unpaid_break_minutes' => 'integer',
            'core_hours_covered' => 'boolean',
        ];
    }
}
