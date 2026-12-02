<?php

namespace App\Models;

use Database\Factories\OvertimeRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['tenant_id', 'employee_id', 'created_by_user_id', 'source', 'planned_start_at', 'planned_end_at', 'reason', 'status', 'workflow_snapshot', 'submitted_at', 'completed_at'])]
class OvertimeRequest extends Model
{
    /** @use HasFactory<OvertimeRequestFactory> */
    use HasFactory, HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return HasMany<OvertimeApprovalStep, $this> */
    public function approvalSteps(): HasMany
    {
        return $this->hasMany(OvertimeApprovalStep::class)->orderBy('step_order');
    }

    protected function casts(): array
    {
        return [
            'planned_start_at' => 'immutable_datetime',
            'planned_end_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'workflow_snapshot' => 'array',
        ];
    }
}
