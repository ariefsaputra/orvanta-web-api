<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'leave_types_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'leave_types_tenant_code_unique');
        });

        Schema::create('leave_approval_workflow_steps', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedSmallInteger('step_order');
            $table->unsignedBigInteger('approver_user_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'leave_workflow_tenant_id_unique');
            $table->unique(['tenant_id', 'step_order'], 'leave_workflow_tenant_order_unique');
            $table->index(['tenant_id', 'approver_user_id'], 'leave_workflow_approver_index');
            $table->foreign(['tenant_id', 'approver_user_id'], 'leave_workflow_approver_membership_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });

        Schema::create('leave_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('employee_id');
            $table->uuid('leave_type_id');
            $table->unsignedBigInteger('requested_by_user_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->text('reason');
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->json('workflow_snapshot');
            $table->timestamp('submitted_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'leave_requests_tenant_id_unique');
            $table->index(
                ['tenant_id', 'employee_id', 'status', 'start_date', 'end_date'],
                'leave_requests_employee_dates_index',
            );
            $table->index(['tenant_id', 'status', 'submitted_at'], 'leave_requests_status_submitted_index');
            $table->foreign(['tenant_id', 'employee_id'], 'leave_requests_employee_tenant_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'leave_type_id'], 'leave_requests_type_tenant_fk')
                ->references(['tenant_id', 'id'])->on('leave_types')->restrictOnDelete();
            $table->foreign(['tenant_id', 'requested_by_user_id'], 'leave_requests_requester_membership_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });

        Schema::create('leave_request_approval_steps', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('leave_request_id');
            $table->unsignedSmallInteger('step_order');
            $table->unsignedBigInteger('approver_user_id');
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'leave_request_id', 'step_order'],
                'leave_request_steps_order_unique',
            );
            $table->index(
                ['tenant_id', 'approver_user_id', 'status'],
                'leave_request_steps_approver_status_index',
            );
            $table->foreign(['tenant_id', 'leave_request_id'], 'leave_request_steps_request_tenant_fk')
                ->references(['tenant_id', 'id'])->on('leave_requests')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'approver_user_id'], 'leave_request_steps_approver_membership_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });

        Schema::create('leave_request_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('leave_request_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->string('event_type', 40);
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(
                ['tenant_id', 'leave_request_id', 'created_at'],
                'leave_request_events_request_created_index',
            );
            $table->foreign(['tenant_id', 'leave_request_id'], 'leave_request_events_request_tenant_fk')
                ->references(['tenant_id', 'id'])->on('leave_requests')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'], 'leave_request_events_actor_membership_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });

        Schema::create('leave_configuration_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('actor_user_id');
            $table->string('event_type', 40);
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(
                ['tenant_id', 'event_type', 'created_at'],
                'leave_configuration_events_tenant_created_index',
            );
            $table->foreign(['tenant_id', 'actor_user_id'], 'leave_configuration_events_actor_membership_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach ([
            'leave_configuration_events',
            'leave_request_events',
            'leave_request_approval_steps',
            'leave_requests',
            'leave_approval_workflow_steps',
            'leave_types',
        ] as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('Cannot roll back leave management while leave data exists.');
            }
        }

        Schema::dropIfExists('leave_configuration_events');
        Schema::dropIfExists('leave_request_events');
        Schema::dropIfExists('leave_request_approval_steps');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_approval_workflow_steps');
        Schema::dropIfExists('leave_types');
    }
};
