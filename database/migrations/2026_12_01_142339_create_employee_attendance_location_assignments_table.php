<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_attendance_location_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('employee_id');
            $table->uuid('work_location_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->dateTime('archived_at', 6)->nullable();
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamps(6);

            $table->unique(['tenant_id', 'id'], 'employee_att_locations_tenant_id_unique');
            $table->index(
                ['tenant_id', 'employee_id', 'work_location_id', 'effective_from'],
                'employee_att_locations_employee_location_index',
            );
            $table->foreign(['tenant_id', 'employee_id'], 'employee_att_locations_employee_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'work_location_id'], 'employee_att_locations_location_fk')
                ->references(['tenant_id', 'id'])->on('work_locations')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_user_id'], 'employee_att_locations_actor_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('employee_attendance_location_assignments')->exists()) {
            throw new LogicException('Cannot roll back additional attendance locations while assignment history exists.');
        }

        Schema::dropIfExists('employee_attendance_location_assignments');
    }
};
