<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_invitations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('employee_id');
            $table->unsignedBigInteger('invited_by_user_id');
            $table->char('recipient_email_hmac', 64);
            $table->unsignedTinyInteger('digest_key_version');
            $table->unsignedTinyInteger('signing_key_version');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('token_version')->default(1);
            $table->timestamp('expires_at');
            $table->unsignedBigInteger('claimed_user_id')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'employee_invitations_tenant_id_unique');
            $table->uuid('pending_employee_id')
                ->nullable()
                ->storedAs("CASE WHEN status = 'pending' THEN employee_id ELSE NULL END");
            $table->unique(
                ['tenant_id', 'pending_employee_id'],
                'employee_invitations_pending_employee_unique',
            );
            $table->index(
                ['tenant_id', 'employee_id', 'status', 'expires_at'],
                'employee_invitations_employee_status_expiry_index',
            );
            $table->index(['status', 'expires_at'], 'employee_invitations_status_expiry_index');

            $table->foreign(['tenant_id', 'employee_id'], 'employee_invitations_employee_tenant_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'invited_by_user_id'], 'employee_invitations_inviter_member_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
            $table->foreign(['tenant_id', 'claimed_user_id'], 'employee_invitations_claimed_member_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });

        Schema::create('employee_invitation_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('employee_id');
            $table->uuid('invitation_id')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('event_type', 40);
            $table->string('delivery_kind', 20)->nullable();
            $table->unsignedInteger('token_version')->nullable();
            $table->timestamp('occurred_at', 6);
            $table->json('context')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();

            $table->index(
                ['tenant_id', 'employee_id', 'event_type', 'occurred_at'],
                'employee_invitation_events_quota_index',
            );
            $table->index(
                ['tenant_id', 'invitation_id', 'occurred_at'],
                'employee_invitation_events_invitation_index',
            );
            $table->foreign(['tenant_id', 'employee_id'], 'employee_invitation_events_employee_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'invitation_id'], 'employee_invitation_events_invitation_fk')
                ->references(['tenant_id', 'id'])->on('employee_invitations')->restrictOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'], 'employee_invitation_events_actor_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });

        Schema::create('employee_invitation_outbox', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('invitation_id');
            $table->unsignedInteger('delivery_version');
            $table->string('delivery_kind', 20);
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedInteger('dispatch_attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('queued_at')->nullable();
            $table->unsignedBigInteger('queue_job_id')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('last_error_stage', 20)->nullable();
            $table->string('last_error_code', 100)->nullable();
            $table->string('error_summary', 1000)->nullable();
            $table->string('cancellation_reason', 50)->nullable();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'invitation_id', 'delivery_version'],
                'employee_invitation_outbox_delivery_unique',
            );
            $table->index(
                ['status', 'available_at', 'id'],
                'employee_invitation_outbox_available_index',
            );
            $table->index(
                ['status', 'queued_at', 'id'],
                'employee_invitation_outbox_queued_index',
            );
            $table->index(
                ['status', 'lease_expires_at', 'id'],
                'employee_invitation_outbox_lease_index',
            );
            $table->foreign(['tenant_id', 'invitation_id'], 'employee_invitation_outbox_invitation_fk')
                ->references(['tenant_id', 'id'])->on('employee_invitations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('employee_invitation_outbox')->exists()
            || DB::table('employee_invitation_events')->exists()
            || DB::table('employee_invitations')->exists()) {
            throw new LogicException(
                'Cannot roll back employee invitations while delivery, audit, or invitation history exists.',
            );
        }

        Schema::dropIfExists('employee_invitation_outbox');
        Schema::dropIfExists('employee_invitation_events');
        Schema::dropIfExists('employee_invitations');
    }
};
