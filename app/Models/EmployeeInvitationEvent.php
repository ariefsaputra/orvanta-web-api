<?php

namespace App\Models;

use Database\Factories\EmployeeInvitationEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'tenant_id',
    'employee_id',
    'invitation_id',
    'actor_user_id',
    'event_type',
    'delivery_kind',
    'token_version',
    'occurred_at',
    'context',
])]
class EmployeeInvitationEvent extends Model
{
    /** @use HasFactory<EmployeeInvitationEventFactory> */
    use HasFactory, HasUuids;

    public $timestamps = false;

    /**
     * @return BelongsTo<EmployeeInvitation, $this>
     */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(EmployeeInvitation::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token_version' => 'integer',
            'occurred_at' => 'datetime',
            'context' => 'array',
        ];
    }
}
