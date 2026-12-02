<?php

namespace App\Models;

use Database\Factories\AttendancePolicyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'tenant_id',
    'max_gps_accuracy_meters',
    'capture_freshness_seconds',
    'early_clock_in_minutes',
    'late_clock_in_cutoff_minutes',
    'missing_clock_out_grace_minutes',
    'selfie_max_bytes',
])]
class AttendancePolicy extends Model
{
    /** @use HasFactory<AttendancePolicyFactory> */
    use HasFactory;

    protected $primaryKey = 'tenant_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'max_gps_accuracy_meters' => 'decimal:2',
            'capture_freshness_seconds' => 'integer',
            'early_clock_in_minutes' => 'integer',
            'late_clock_in_cutoff_minutes' => 'integer',
            'missing_clock_out_grace_minutes' => 'integer',
            'selfie_max_bytes' => 'integer',
        ];
    }
}
