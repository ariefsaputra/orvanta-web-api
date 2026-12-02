<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable([
    'tenant_id',
    'attendance_photo_id',
    'actor_user_id',
    'accessed_at',
])]
class AttendancePhotoAccessEvent extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Attendance photo access events are immutable.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Attendance photo access events are immutable.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'accessed_at' => 'immutable_datetime',
        ];
    }
}
