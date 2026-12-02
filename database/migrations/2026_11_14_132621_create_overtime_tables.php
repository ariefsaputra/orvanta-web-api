<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overtime_workflow_steps', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedSmallInteger('step_order');
            $table->unsignedBigInteger('approver_user_id');
            $table->timestamps();
            $table->unique(['tenant_id', 'step_order'], 'overtime_workflow_order_unique');
            $table->foreign(['tenant_id', 'approver_user_id'], 'overtime_workflow_approver_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('employee_id');
            $table->unsignedBigInteger('created_by_user_id');
            $table->enum('source', ['employee', 'owner']);
            $table->dateTime('planned_start_at');
            $table->dateTime('planned_end_at');
            $table->text('reason');
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->json('workflow_snapshot');
            $table->timestamp('submitted_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'overtime_requests_tenant_id_unique');
            $table->index(['tenant_id', 'employee_id', 'status', 'planned_start_at', 'planned_end_at'], 'overtime_requests_overlap_index');
            $table->foreign(['tenant_id', 'employee_id'], 'overtime_requests_employee_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_user_id'], 'overtime_requests_creator_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
        Schema::create('overtime_approval_steps', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('overtime_request_id');
            $table->unsignedSmallInteger('step_order');
            $table->unsignedBigInteger('approver_user_id');
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'overtime_request_id', 'step_order'], 'overtime_approval_order_unique');
            $table->foreign(['tenant_id', 'overtime_request_id'], 'overtime_approval_request_fk')
                ->references(['tenant_id', 'id'])->on('overtime_requests')->restrictOnDelete();
            $table->foreign(['tenant_id', 'approver_user_id'], 'overtime_approval_approver_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
        Schema::create('overtime_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('overtime_request_id')->nullable();
            $table->unsignedBigInteger('actor_user_id');
            $table->string('event_type', 40);
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'overtime_request_id', 'created_at'], 'overtime_events_request_index');
            $table->foreign(['tenant_id', 'overtime_request_id'], 'overtime_events_request_fk')
                ->references(['tenant_id', 'id'])->on('overtime_requests')->restrictOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'], 'overtime_events_actor_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['overtime_events', 'overtime_approval_steps', 'overtime_requests', 'overtime_workflow_steps'] as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('Cannot roll back overtime while overtime data exists.');
            }
        }
        Schema::dropIfExists('overtime_events');
        Schema::dropIfExists('overtime_approval_steps');
        Schema::dropIfExists('overtime_requests');
        Schema::dropIfExists('overtime_workflow_steps');
    }
};
