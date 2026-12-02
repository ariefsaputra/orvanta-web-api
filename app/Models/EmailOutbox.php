<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'event_type',
    'payload',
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
    'idempotency_key_hash',
    'idempotency_key_version',
    'last_error_stage',
    'last_error_code',
    'error_summary',
    'cancellation_reason',
])]
class EmailOutbox extends Model
{
    use HasUuids;

    protected $table = 'email_outbox';

    public const EVENT_EMAIL_VERIFICATION_REQUESTED = 'email_verification_requested';

    public const STATUS_PENDING = 'pending';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const VERIFICATION_NOTIFICATION_ROUTE = '/api/v1/auth/email/verification-notification';

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'dispatch_attempts' => 'integer',
            'queue_job_id' => 'integer',
            'idempotency_key_version' => 'integer',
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
