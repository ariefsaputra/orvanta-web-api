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
                ['tenant_id', 'id', 'employee_id'],
                'employee_assignments_attendance_source_unique',
            );
        });

        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->dropForeign(DB::getDriverName() === 'sqlite'
                ? ['tenant_id', 'employee_assignment_id', 'employee_id', 'work_location_id']
                : 'attendance_records_hr_assignment_fk');
            $table->uuid('employee_schedule_assignment_id')->nullable()->change();
            $table->uuid('attendance_default_configuration_id')
                ->nullable()
                ->after('employee_schedule_assignment_id');
            $table->index(
                ['tenant_id', 'attendance_default_configuration_id'],
                'attendance_records_default_configuration_index',
            );
            $table->foreign(
                ['tenant_id', 'employee_assignment_id', 'employee_id'],
                'attendance_records_hr_assignment_fk',
            )->references(['tenant_id', 'id', 'employee_id'])
                ->on('employee_assignments')
                ->restrictOnDelete();
            $table->foreign(
                ['tenant_id', 'attendance_default_configuration_id'],
                'attendance_records_default_configuration_fk',
            )->references(['tenant_id', 'id'])
                ->on('attendance_default_configurations')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('attendance_records')
            ->whereNotNull('attendance_default_configuration_id')
            ->orWhereNull('employee_schedule_assignment_id')
            ->exists()) {
            throw new LogicException(
                'Cannot roll back attendance default fallback while attendance records reference it.',
            );
        }

        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->dropForeign(DB::getDriverName() === 'sqlite'
                ? ['tenant_id', 'employee_assignment_id', 'employee_id']
                : 'attendance_records_hr_assignment_fk');
            $table->dropForeign(DB::getDriverName() === 'sqlite'
                ? ['tenant_id', 'attendance_default_configuration_id']
                : 'attendance_records_default_configuration_fk');
            $table->dropIndex('attendance_records_default_configuration_index');
            $table->dropColumn('attendance_default_configuration_id');
            $table->uuid('employee_schedule_assignment_id')->nullable(false)->change();
            $table->foreign(
                ['tenant_id', 'employee_assignment_id', 'employee_id', 'work_location_id'],
                'attendance_records_hr_assignment_fk',
            )->references(['tenant_id', 'id', 'employee_id', 'work_location_id'])
                ->on('employee_assignments')
                ->restrictOnDelete();
        });

        Schema::table('employee_assignments', function (Blueprint $table): void {
            $table->dropUnique('employee_assignments_attendance_source_unique');
        });
    }
};
