<?php

namespace App\Models;

use Database\Factories\EmployeeInvitationOutboxFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'tenant_id',
    'invitation_id',
    'delivery_version',
    'delivery_kind',
    'status',
    'attempts',
    'dispatch_attempts',
    'available_at',
    'queued_at',
    'queue_job_id',
    'processing_started_at',
    'lease_expires_at',
    'lease_token',
    'processed_at',
    'failed_at',
    'cancelled_at',
    'last_error_stage',
    'last_error_code',
    'error_summary',
    'cancellation_reason',
])]
class EmployeeInvitationOutbox extends Model
{
    /** @use HasFactory<EmployeeInvitationOutboxFactory> */
    use HasFactory, HasUuids;

    protected $table = 'employee_invitation_outbox';

    public const STATUS_PENDING = 'pending';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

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
            'delivery_version' => 'integer',
            'attempts' => 'integer',
            'dispatch_attempts' => 'integer',
            'queue_job_id' => 'integer',
            'available_at' => 'datetime',
            'queued_at' => 'datetime',
            'processing_started_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'processed_at' => 'datetime',
            'failed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
