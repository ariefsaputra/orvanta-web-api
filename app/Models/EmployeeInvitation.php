<?php

namespace App\Models;

use Database\Factories\EmployeeInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'tenant_id',
    'employee_id',
    'invited_by_user_id',
    'recipient_email_hmac',
    'digest_key_version',
    'signing_key_version',
    'status',
    'token_version',
    'expires_at',
    'claimed_user_id',
    'accepted_at',
    'cancelled_at',
])]
class EmployeeInvitation extends Model
{
    /** @use HasFactory<EmployeeInvitationFactory> */
    use HasFactory, HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const DELIVERY_INITIAL = 'initial';

    public const DELIVERY_RESEND = 'resend';

    public const DELIVERY_REINVITE = 'reinvite';

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function claimedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_user_id');
    }

    /**
     * @return HasMany<EmployeeInvitationEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(EmployeeInvitationEvent::class, 'invitation_id');
    }

    /**
     * @return HasMany<EmployeeInvitationOutbox, $this>
     */
    public function outbox(): HasMany
    {
        return $this->hasMany(EmployeeInvitationOutbox::class, 'invitation_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'digest_key_version' => 'integer',
            'signing_key_version' => 'integer',
            'token_version' => 'integer',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
