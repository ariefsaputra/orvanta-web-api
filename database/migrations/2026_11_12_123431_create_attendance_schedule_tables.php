<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_location_settings', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('work_location_id');
            $table->string('timezone', 64);
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'attendance_location_settings_tenant_id_unique');
            $table->unique(
                ['tenant_id', 'work_location_id'],
                'attendance_location_settings_location_unique',
            );
            $table->foreign(['tenant_id', 'work_location_id'], 'attendance_location_settings_location_fk')
                ->references(['tenant_id', 'id'])
                ->on('work_locations')
                ->restrictOnDelete();
        });

        Schema::create('attendance_shifts', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name', 255);
            $table->string('kind', 16);
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->boolean('ends_next_day')->nullable();
            $table->time('earliest_start_time')->nullable();
            $table->time('latest_start_time')->nullable();
            $table->time('core_start_time')->nullable();
            $table->time('core_end_time')->nullable();
            $table->unsignedSmallInteger('required_work_minutes')->nullable();
            $table->unsignedSmallInteger('late_grace_minutes')->default(0);
            $table->unsignedSmallInteger('early_departure_grace_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'attendance_shifts_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'attendance_shifts_tenant_code_unique');
            $table->index(['tenant_id', 'is_active', 'name'], 'attendance_shifts_tenant_active_name_index');
        });

        Schema::create('attendance_shift_breaks', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('shift_id');
            $table->unsignedSmallInteger('start_offset_minutes');
            $table->unsignedSmallInteger('end_offset_minutes');
            $table->boolean('is_paid');
            $table->unsignedTinyInteger('sort_order');
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'attendance_shift_breaks_tenant_id_unique');
            $table->unique(
                ['tenant_id', 'shift_id', 'sort_order'],
                'attendance_shift_breaks_shift_order_unique',
            );
            $table->index(['tenant_id', 'shift_id'], 'attendance_shift_breaks_shift_index');
            $table->foreign(['tenant_id', 'shift_id'], 'attendance_shift_breaks_shift_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_shifts')
                ->cascadeOnDelete();
        });

        Schema::create('attendance_work_schedules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name', 255);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'attendance_work_schedules_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'attendance_work_schedules_tenant_code_unique');
            $table->index(
                ['tenant_id', 'is_active', 'name'],
                'attendance_work_schedules_tenant_active_name_index',
            );
        });

        Schema::create('attendance_work_schedule_days', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('tenant_id');
            $table->uuid('work_schedule_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->boolean('is_working_day');
            $table->uuid('shift_id')->nullable();
            $table->timestamps();

            $table->primary(
                ['tenant_id', 'work_schedule_id', 'day_of_week'],
                'attendance_work_schedule_days_primary',
            );
            $table->unique(
                ['tenant_id', 'work_schedule_id', 'day_of_week', 'shift_id'],
                'attendance_work_schedule_days_shift_unique',
            );
            $table->foreign(['tenant_id', 'work_schedule_id'], 'attendance_schedule_days_schedule_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_work_schedules')
                ->cascadeOnDelete();
            $table->foreign(['tenant_id', 'shift_id'], 'attendance_schedule_days_shift_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_shifts')
                ->restrictOnDelete();
        });

        Schema::create('employee_schedule_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('employee_id');
            $table->uuid('work_schedule_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'employee_schedule_assignments_tenant_id_unique');
            $table->unique(
                ['tenant_id', 'id', 'employee_id', 'work_schedule_id'],
                'employee_schedule_assignments_occurrence_unique',
            );
            $table->index(
                ['tenant_id', 'employee_id', 'effective_from', 'effective_to'],
                'employee_schedule_assignments_employee_dates_index',
            );
            $table->index(
                ['tenant_id', 'work_schedule_id', 'effective_from'],
                'employee_schedule_assignments_schedule_dates_index',
            );
            $table->foreign(['tenant_id', 'employee_id'], 'employee_schedule_assignments_employee_fk')
                ->references(['tenant_id', 'id'])
                ->on('employees')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'work_schedule_id'], 'employee_schedule_assignments_schedule_fk')
                ->references(['tenant_id', 'id'])
                ->on('attendance_work_schedules')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_user_id'], 'employee_schedule_assignments_actor_fk')
                ->references(['tenant_id', 'user_id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach ([
            'employee_schedule_assignments',
            'attendance_work_schedule_days',
            'attendance_work_schedules',
            'attendance_shift_breaks',
            'attendance_shifts',
            'attendance_location_settings',
        ] as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException(
                    "Cannot roll back attendance scheduling while {$table} contains configuration or assignment history.",
                );
            }
        }

        Schema::dropIfExists('employee_schedule_assignments');
        Schema::dropIfExists('attendance_work_schedule_days');
        Schema::dropIfExists('attendance_work_schedules');
        Schema::dropIfExists('attendance_shift_breaks');
        Schema::dropIfExists('attendance_shifts');
        Schema::dropIfExists('attendance_location_settings');
    }
};
