<?php

namespace App\Models;

use Database\Factories\AttendanceLocationSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['tenant_id', 'work_location_id', 'timezone'])]
class AttendanceLocationSetting extends Model
{
    /** @use HasFactory<AttendanceLocationSettingFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<WorkLocation, $this>
     */
    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class);
    }
}
