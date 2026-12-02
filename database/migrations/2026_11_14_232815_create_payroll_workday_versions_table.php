<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_workday_versions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('work_schedule_id');
            $table->date('effective_date');
            $table->unsignedInteger('revision');
            $table->json('days');
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamps();
            $table->unique(['tenant_id', 'work_schedule_id', 'effective_date', 'revision'], 'payroll_workday_revision_unique');
            $table->foreign(['tenant_id', 'work_schedule_id'], 'payroll_workday_schedule_fk')
                ->references(['tenant_id', 'id'])->on('attendance_work_schedules')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_user_id'], 'payroll_workday_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('payroll_workday_versions')->exists()) {
            throw new LogicException('Cannot roll back payroll workday history while versions exist.');
        }

        Schema::dropIfExists('payroll_workday_versions');
    }
};
