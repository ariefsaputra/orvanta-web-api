<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'tenant_id',
    'attendance_event_id',
    'storage_path',
    'mime_type',
    'size_bytes',
    'sha256',
    'width',
    'height',
    'uploaded_at',
])]
class AttendancePhoto extends Model
{
    use HasUuids;

    /**
     * @return BelongsTo<AttendanceEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(AttendanceEvent::class, 'attendance_event_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'uploaded_at' => 'immutable_datetime',
        ];
    }
}
