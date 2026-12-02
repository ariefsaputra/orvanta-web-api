<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_assignments', function (Blueprint $table): void {
            $table->unique(
                ['tenant_id', 'id', 'employee_id', 'work_location_id'],
                'employee_assignments_attendance_record_unique',
            );
        });

        Schema::create('attendance_policies', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('tenant_id')->primary();
            $table->decimal('max_gps_accuracy_meters', 8, 2)->default(50);
            $table->unsignedSmallInteger('capture_freshness_seconds')->default(120);
            $table->unsignedSmallInteger('early_clock_in_minutes')->default(60);
            $table->unsignedSmallInteger('late_clock_in_cutoff_minutes')->default(240);
            $table->unsignedSmallInteger('missing_clock_out_grace_minutes')->default(120);
            $table->unsignedInteger('selfie_max_bytes')->default(5242880);
            $table->timestamps(6);

            $table->foreign('tenant_id', 'attendance_policies_tenant_fk')
                ->references('id')
                ->on('tenants')
                ->cascadeOnDelete();
        });

        Schema::create('attendance_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('employee_id');
            $table->date('work_date');
            $table->unsignedTinyInteger('schedule_day_of_week');
            $table->string('status', 32)->default('scheduled');
            $table->uuid('employee_assignment_id');
            $table->uuid('employee_schedule_assignment_id');
            $table->uuid('work_schedule_id');
            $table->uuid('shift_id');
            $table->uuid('work_location_id');
            $table->string('timezone', 64);
            $table->decimal('location_latitude', 10, 7);
            $table->decimal('location_longitude', 10, 7);
            $table->unsignedInteger('geofence_radius_meters');
            $table->string('shift_kind', 16);
            $table->dateTime('scheduled_start_at', 6)->nullable();
            $table->dateTime('scheduled_end_at', 6)->nullable();
            $table->json('rule_snapshot');
            $table->dateTime('clocked_in_at', 6)->nullable();
            $table->dateTime('clocked_out_at', 6)->nullable();
            $table->string('arrival_status', 16)->nullable();
            $table->string('departure_status', 16)->nullable();
            $table->boolean('core_hours_covered')->nullable();
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('early_departure_minutes')->default(0);
            $table->unsignedInteger('worked_minutes')->default(0);
            $table->unsignedInteger('unpaid_break_minutes')->default(0);
            $table->timestamps(6);

            $table->unique(['tenant_id', 'id'], 'attendance_records_tenant_id_unique');
            $table->unique(
                ['tenant_id', 'employee_id', 'work_date'],
                'attendance_records_employee_work_date_unique',
            );
            $table->index(
                ['tenant_id', 'work_date', 'status'],
                'attendance_records_tenant_date_status_index',
            );
            $table->index(
                ['tenant_id', 'employee_id', 'work_date'],
                'attendance_records_tenant_employee_date_index',
            );
            $table->index(
                ['tenant_id', 'work_location_id', 'work_date'],
                'attendance_records_tenant_location_date_index',
            );
            $table->foreign(['tenant_id', 'employee_id'], 'attendance_records_employee_fk')
                ->references(['tenant_id', 'id'])
                ->on('employees')
                ->restrictOnDelete();
            $table->foreign(
                ['tenant_id', 'employee_assignment_id', 'employee_id', 'work_location_id'],
                'attendance_records_hr_assignment_fk',
            )->references(['tenant_id', 'id', 'employee_id', 'work_location_id'])
                ->on('employee_assignments')
                ->restrictOnDelete();
            $table->foreign(
                ['tenant_id', 'employee_schedule_assignment_id', 'employee_id', 'work_schedule_id'],
                'attendance_records_schedule_assignment_fk',
            )->references(['tenant_id', 'id', 'employee_id', 'work_schedule_id'])
                ->on('employee_schedule_assignments')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'work_schedule_id'], 'attendance_records_schedule_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_work_schedules')
                ->restrictOnDelete();
            $table->foreign(
                ['tenant_id', 'work_schedule_id', 'schedule_day_of_week', 'shift_id'],
                'attendance_records_schedule_day_fk',
            )->references(['tenant_id', 'work_schedule_id', 'day_of_week', 'shift_id'])
                ->on('attendance_work_schedule_days')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'shift_id'], 'attendance_records_shift_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_shifts')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'work_location_id'], 'attendance_records_location_fk')
                ->references(['tenant_id', 'id'])
                ->on('work_locations')
                ->restrictOnDelete();
        });

        Schema::create('attendance_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('attendance_record_id');
            $table->string('event_type', 40);
            $table->string('punch_slot', 16)->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->dateTime('occurred_at', 6);
            $table->dateTime('captured_at', 6)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_meters', 9, 2)->nullable();
            $table->decimal('distance_meters', 12, 2)->nullable();
            $table->string('geofence_result', 16)->nullable();
            $table->json('metadata')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique(['tenant_id', 'id'], 'attendance_events_tenant_id_unique');
            $table->unique(
                ['tenant_id', 'attendance_record_id', 'punch_slot'],
                'attendance_events_record_punch_slot_unique',
            );
            $table->index(
                ['tenant_id', 'attendance_record_id', 'occurred_at'],
                'attendance_events_record_occurred_index',
            );
            $table->foreign(['tenant_id', 'attendance_record_id'], 'attendance_events_record_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_records')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'], 'attendance_events_actor_fk')
                ->references(['tenant_id', 'user_id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();
        });

        Schema::create('attendance_photos', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('attendance_event_id');
            $table->string('storage_path', 255);
            $table->string('mime_type', 100);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->dateTime('uploaded_at', 6);
            $table->timestamps(6);

            $table->unique(['tenant_id', 'id'], 'attendance_photos_tenant_id_unique');
            $table->unique(
                ['tenant_id', 'attendance_event_id'],
                'attendance_photos_event_unique',
            );
            $table->foreign(['tenant_id', 'attendance_event_id'], 'attendance_photos_event_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_events')
                ->restrictOnDelete();
        });

        Schema::create('attendance_photo_access_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('attendance_photo_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->dateTime('accessed_at', 6);

            $table->index(
                ['tenant_id', 'attendance_photo_id', 'accessed_at'],
                'attendance_photo_access_photo_time_index',
            );
            $table->foreign(['tenant_id', 'attendance_photo_id'], 'attendance_photo_access_photo_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_photos')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'], 'attendance_photo_access_actor_fk')
                ->references(['tenant_id', 'user_id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();
        });

        Schema::create('attendance_idempotency_keys', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('employee_id');
            $table->string('key', 128);
            $table->string('command_type', 16);
            $table->char('request_fingerprint', 64);
            $table->uuid('attendance_record_id');
            $table->unsignedSmallInteger('response_status');
            $table->json('response_body');
            $table->dateTime('expires_at', 6)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique(
                ['tenant_id', 'employee_id', 'key'],
                'attendance_idempotency_employee_key_unique',
            );
            $table->index(
                ['tenant_id', 'employee_id', 'command_type', 'created_at'],
                'attendance_idempotency_employee_command_index',
            );
            $table->foreign(['tenant_id', 'employee_id'], 'attendance_idempotency_employee_fk')
                ->references(['tenant_id', 'id'])
                ->on('employees')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'attendance_record_id'], 'attendance_idempotency_record_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_records')
                ->restrictOnDelete();
        });

        Schema::create('attendance_configuration_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('subject_type', 32);
            $table->string('subject_id', 64);
            $table->string('event_type', 32);
            $table->json('changed_fields');
            $table->dateTime('occurred_at', 6);

            $table->index(
                ['tenant_id', 'subject_type', 'subject_id', 'occurred_at'],
                'attendance_configuration_events_subject_index',
            );
            $table->foreign('tenant_id', 'attendance_configuration_events_tenant_fk')
                ->references('id')
                ->on('tenants')
                ->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'], 'attendance_configuration_events_actor_fk')
                ->references(['tenant_id', 'user_id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE attendance_events ADD CONSTRAINT attendance_events_punch_slot_check CHECK (
                    (event_type = 'clocked_in' AND punch_slot = 'clock_in')
                    OR (event_type = 'clocked_out' AND punch_slot = 'clock_out')
                    OR (event_type NOT IN ('clocked_in', 'clocked_out') AND punch_slot IS NULL)
                )",
            );
            DB::statement(
                'ALTER TABLE attendance_events ADD CONSTRAINT attendance_events_coordinates_check CHECK (
                    (latitude IS NULL OR latitude BETWEEN -90 AND 90)
                    AND (longitude IS NULL OR longitude BETWEEN -180 AND 180)
                    AND (accuracy_meters IS NULL OR accuracy_meters > 0)
                    AND (distance_meters IS NULL OR distance_meters >= 0)
                )',
            );
            DB::statement(
                'ALTER TABLE attendance_photos ADD CONSTRAINT attendance_photos_size_check CHECK (
                    size_bytes > 0 AND size_bytes <= 5242880
                )',
            );
            DB::statement(
                'ALTER TABLE attendance_policies ADD CONSTRAINT attendance_policies_bounds_check CHECK (
                    max_gps_accuracy_meters > 0 AND max_gps_accuracy_meters <= 10000
                    AND capture_freshness_seconds BETWEEN 1 AND 3600
                    AND early_clock_in_minutes BETWEEN 0 AND 1440
                    AND late_clock_in_cutoff_minutes BETWEEN 0 AND 1440
                    AND missing_clock_out_grace_minutes BETWEEN 0 AND 1440
                    AND selfie_max_bytes BETWEEN 1024 AND 5242880
                )',
            );
            DB::statement(
                'ALTER TABLE attendance_records ADD CONSTRAINT attendance_records_values_check CHECK (
                    schedule_day_of_week BETWEEN 1 AND 7
                    AND location_latitude BETWEEN -90 AND 90
                    AND location_longitude BETWEEN -180 AND 180
                    AND geofence_radius_meters > 0
                )',
            );
        }
    }

    public function down(): void
    {
        foreach ([
            'attendance_configuration_events',
            'attendance_idempotency_keys',
            'attendance_photo_access_events',
            'attendance_photos',
            'attendance_events',
            'attendance_records',
            'attendance_policies',
        ] as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException(
                    "Cannot roll back attendance engine while {$table} contains attendance or configuration history.",
                );
            }
        }

        Schema::dropIfExists('attendance_configuration_events');
        Schema::dropIfExists('attendance_idempotency_keys');
        Schema::dropIfExists('attendance_photo_access_events');
        Schema::dropIfExists('attendance_photos');
        Schema::dropIfExists('attendance_events');
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('attendance_policies');

        Schema::table('employee_assignments', function (Blueprint $table): void {
            $table->dropUnique('employee_assignments_attendance_record_unique');
        });
    }
};
