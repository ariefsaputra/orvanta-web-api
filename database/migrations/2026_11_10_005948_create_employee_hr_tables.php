<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('employee_number', 50);
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('display_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('gender', 30)->nullable();
            $table->text('address')->nullable();
            $table->string('profile_photo_path')->nullable();
            $table->date('join_date');
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'id'], 'employees_tenant_id_unique');
            $table->unique(['tenant_id', 'employee_number'], 'employees_tenant_number_unique');
            $table->index(['tenant_id', 'status', 'last_name', 'first_name'], 'employees_tenant_status_name_index');
            $table->index(['tenant_id', 'email'], 'employees_tenant_email_index');
        });

        Schema::create('employee_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('employee_id');
            $table->uuid('department_id')->nullable();
            $table->uuid('position_id')->nullable();
            $table->uuid('manager_employee_id')->nullable();
            $table->uuid('work_location_id')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'employee_assignments_tenant_id_unique');
            $table->index(['tenant_id', 'employee_id', 'effective_from'], 'assignments_tenant_employee_from_index');
            $table->index(['tenant_id', 'manager_employee_id'], 'assignments_tenant_manager_index');
            $table->foreign(['tenant_id', 'employee_id'], 'assignments_employee_tenant_foreign')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'department_id'], 'assignments_department_tenant_foreign')
                ->references(['tenant_id', 'id'])->on('departments')->restrictOnDelete();
            $table->foreign(['tenant_id', 'position_id'], 'assignments_position_tenant_foreign')
                ->references(['tenant_id', 'id'])->on('positions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'manager_employee_id'], 'assignments_manager_tenant_foreign')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'work_location_id'], 'assignments_location_tenant_foreign')
                ->references(['tenant_id', 'id'])->on('work_locations')->restrictOnDelete();
        });

        Schema::create('employment_contracts', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('employee_id');
            $table->string('contract_number', 80);
            $table->string('contract_type', 30);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'employment_contracts_tenant_id_unique');
            $table->unique(['tenant_id', 'contract_number'], 'contracts_tenant_number_unique');
            $table->index(['tenant_id', 'employee_id', 'start_date', 'end_date'], 'contracts_employee_dates_index');
            $table->foreign(['tenant_id', 'employee_id'], 'contracts_employee_tenant_foreign')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
        });

        Schema::create('employee_documents', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('employee_id');
            $table->string('document_type', 40);
            $table->string('title');
            $table->string('original_filename');
            $table->string('storage_path');
            $table->string('mime_type', 100);
            $table->unsignedInteger('size_bytes');
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'employee_documents_tenant_id_unique');
            $table->index(['tenant_id', 'employee_id', 'archived_at'], 'documents_employee_archive_index');
            $table->foreign(['tenant_id', 'employee_id'], 'documents_employee_tenant_foreign')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
        });

        Schema::create('employee_change_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('employee_id');
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 40);
            $table->json('changed_fields')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'employee_id', 'created_at'], 'employee_events_tenant_employee_created_index');
            $table->foreign(['tenant_id', 'employee_id'], 'employee_events_employee_tenant_foreign')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_change_events');
        Schema::dropIfExists('employee_documents');
        Schema::dropIfExists('employment_contracts');
        Schema::dropIfExists('employee_assignments');
        Schema::dropIfExists('employees');
    }
};
