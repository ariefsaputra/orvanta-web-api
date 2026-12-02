<?php

namespace App\Models;

use Database\Factories\AttendanceWorkScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['tenant_id', 'code', 'name', 'is_active'])]
class AttendanceWorkSchedule extends Model
{
    /** @use HasFactory<AttendanceWorkScheduleFactory> */
    use HasFactory, HasUuids;

    /**
     * @return HasMany<EmployeeScheduleAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(EmployeeScheduleAssignment::class, 'work_schedule_id')
            ->where('tenant_id', $this->tenant_id);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
