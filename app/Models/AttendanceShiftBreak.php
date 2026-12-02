<?php

namespace App\Models;

use Database\Factories\AttendanceShiftBreakFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'tenant_id',
    'shift_id',
    'start_offset_minutes',
    'end_offset_minutes',
    'is_paid',
    'sort_order',
])]
class AttendanceShiftBreak extends Model
{
    /** @use HasFactory<AttendanceShiftBreakFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<AttendanceShift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(AttendanceShift::class, 'shift_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_offset_minutes' => 'integer',
            'end_offset_minutes' => 'integer',
            'is_paid' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
