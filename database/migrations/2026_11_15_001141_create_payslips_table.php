<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payslips', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('employee_id');
            $table->date('period');
            $table->date('employment_end_date')->nullable();
            $table->enum('status', ['draft', 'published']);
            $table->unsignedInteger('version');
            $table->json('employee_snapshot');
            $table->json('source_snapshot');
            $table->json('allowances');
            $table->json('deductions');
            $table->decimal('base_amount', 18, 2);
            $table->decimal('gross_amount', 18, 2);
            $table->decimal('deduction_amount', 18, 2);
            $table->decimal('net_amount', 18, 2);
            $table->unsignedBigInteger('created_by_user_id');
            $table->unsignedBigInteger('published_by_user_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'payslips_tenant_id_unique');
            $table->unique(['tenant_id', 'employee_id', 'period'], 'payslips_employee_period_unique');
            $table->foreign(['tenant_id', 'employee_id'], 'payslips_employee_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_user_id'], 'payslips_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
            $table->foreign(['tenant_id', 'published_by_user_id'], 'payslips_publisher_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('payslips')->exists()) {
            throw new LogicException('Cannot roll back payslips while payroll data exists.');
        }

        Schema::dropIfExists('payslips');
    }
};
