<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_salaries', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('employee_id');
            $table->date('effective_date');
            $table->unsignedInteger('revision');
            $table->decimal('monthly_amount', 18, 2);
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamps();
            $table->unique(['tenant_id', 'employee_id', 'effective_date', 'revision'], 'employee_salary_revision_unique');
            $table->foreign(['tenant_id', 'employee_id'], 'employee_salary_employee_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_user_id'], 'employee_salary_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('employee_salaries')->exists()) {
            throw new LogicException('Cannot roll back salary history while salary data exists.');
        }

        Schema::dropIfExists('employee_salaries');
    }
};
