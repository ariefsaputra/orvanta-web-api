<?php

namespace App\Services\Attendance;

use App\Models\AttendanceConfigurationEvent;
use App\Models\AttendancePolicy;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AttendancePolicyService
{
    /**
     * @var array<string, int|float>
     */
    private const DEFAULTS = [
        'max_gps_accuracy_meters' => 50,
        'capture_freshness_seconds' => 120,
        'early_clock_in_minutes' => 60,
        'late_clock_in_cutoff_minutes' => 240,
        'missing_clock_out_grace_minutes' => 120,
        'selfie_max_bytes' => 5242880,
    ];

    public function forTenant(Tenant $tenant): AttendancePolicy
    {
        return AttendancePolicy::query()->firstOrCreate(
            ['tenant_id' => $tenant->getKey()],
            self::DEFAULTS,
        );
    }

    /**
     * @param  array<string, int|float>  $attributes
     */
    public function update(Tenant $tenant, User $actor, array $attributes): AttendancePolicy
    {
        return DB::transaction(function () use ($tenant, $actor, $attributes): AttendancePolicy {
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
            $this->forTenant($tenant);
            $policy = AttendancePolicy::query()
                ->where('tenant_id', $tenant->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $changedFields = [];
            foreach ($attributes as $field => $value) {
                if ((string) $policy->getAttribute($field) !== (string) $value) {
                    $policy->setAttribute($field, $value);
                    $changedFields[] = $field;
                }
            }

            if ($changedFields !== []) {
                $policy->save();
                AttendanceConfigurationEvent::query()->create([
                    'tenant_id' => $tenant->getKey(),
                    'actor_user_id' => $actor->getKey(),
                    'subject_type' => 'attendance_policy',
                    'subject_id' => (string) $tenant->getKey(),
                    'event_type' => 'updated',
                    'changed_fields' => $changedFields,
                    'occurred_at' => now('UTC'),
                ]);
            }

            return $policy->refresh();
        });
    }
}
