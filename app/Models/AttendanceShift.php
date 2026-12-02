<?php

namespace App\Models;

use Database\Factories\AttendanceShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'tenant_id',
    'code',
    'name',
    'kind',
    'start_time',
    'end_time',
    'ends_next_day',
    'earliest_start_time',
    'latest_start_time',
    'core_start_time',
    'core_end_time',
    'required_work_minutes',
    'late_grace_minutes',
    'early_departure_grace_minutes',
    'is_active',
])]
class AttendanceShift extends Model
{
    public const KIND_FIXED = 'fixed';

    public const KIND_FLEXIBLE = 'flexible';

    /** @use HasFactory<AttendanceShiftFactory> */
    use HasFactory, HasUuids;

    /**
     * @return HasMany<AttendanceShiftBreak, $this>
     */
    public function breaks(): HasMany
    {
        return $this->hasMany(AttendanceShiftBreak::class, 'shift_id')->orderBy('sort_order');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ends_next_day' => 'boolean',
            'required_work_minutes' => 'integer',
            'late_grace_minutes' => 'integer',
            'early_departure_grace_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
