<?php

namespace App\Models;

use Database\Factories\OvertimeApprovalStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['tenant_id', 'overtime_request_id', 'step_order', 'approver_user_id', 'status', 'decision_reason', 'decided_at'])]
class OvertimeApprovalStep extends Model
{
    /** @use HasFactory<OvertimeApprovalStepFactory> */
    use HasFactory, HasUuids;

    protected function casts(): array
    {
        return ['step_order' => 'integer', 'approver_user_id' => 'integer', 'decided_at' => 'immutable_datetime'];
    }
}
