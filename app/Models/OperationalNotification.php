<?php

namespace App\Models;

use Database\Factories\OperationalNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'tenant_id', 'employee_id', 'recipient_user_id', 'recipient_role', 'event_type', 'subject_id',
    'details', 'email_status', 'email_error_code', 'read_at', 'email_sent_at',
])]
class OperationalNotification extends Model
{
    /** @use HasFactory<OperationalNotificationFactory> */
    use HasFactory, HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'recipient_user_id' => 'integer', 'details' => 'array',
            'read_at' => 'immutable_datetime', 'email_sent_at' => 'immutable_datetime',
        ];
    }
}
