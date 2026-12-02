<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_default_configurations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('work_schedule_id');
            $table->uuid('work_location_id');
            $table->date('effective_from');
            $table->string('company_timezone', 64);
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamps(6);

            $table->unique(['tenant_id', 'id'], 'attendance_defaults_tenant_id_unique');
            $table->unique(['tenant_id', 'effective_from'], 'attendance_defaults_tenant_date_unique');
            $table->foreign('tenant_id', 'attendance_defaults_tenant_fk')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'work_schedule_id'], 'attendance_defaults_schedule_fk')
                ->references(['tenant_id', 'id'])->on('attendance_work_schedules')->restrictOnDelete();
            $table->foreign(['tenant_id', 'work_location_id'], 'attendance_defaults_location_fk')
                ->references(['tenant_id', 'id'])->on('work_locations')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_user_id'], 'attendance_defaults_actor_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('attendance_default_configurations')->exists()) {
            throw new LogicException('Cannot roll back attendance defaults while configuration history exists.');
        }

        Schema::dropIfExists('attendance_default_configurations');
    }
};
