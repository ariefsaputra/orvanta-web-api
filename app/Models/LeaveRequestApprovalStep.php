<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'tenant_id',
    'leave_request_id',
    'step_order',
    'approver_user_id',
    'status',
    'decision_reason',
    'decided_at',
])]
class LeaveRequestApprovalStep extends Model
{
    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }
}
