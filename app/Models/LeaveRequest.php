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
    'leave_type_id',
    'requested_by_user_id',
    'start_date',
    'end_date',
    'reason',
    'status',
    'workflow_snapshot',
    'submitted_at',
    'completed_at',
])]
class LeaveRequest extends Model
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
     * @return BelongsTo<LeaveType, $this>
     */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /**
     * @return HasMany<LeaveRequestApprovalStep, $this>
     */
    public function approvalSteps(): HasMany
    {
        return $this->hasMany(LeaveRequestApprovalStep::class)->orderBy('step_order');
    }

    /**
     * @return HasMany<LeaveRequestEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(LeaveRequestEvent::class)->orderBy('created_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'workflow_snapshot' => 'array',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
