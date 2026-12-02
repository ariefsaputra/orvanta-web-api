<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('email_outbox', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignId('user_id');
            $table->string('event_type', 100);
            $table->json('payload');
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedInteger('dispatch_attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->char('idempotency_key_hash', 64);
            $table->unsignedTinyInteger('idempotency_key_version');
            $table->string('last_error_stage', 20)->nullable();
            $table->string('last_error_code', 100)->nullable();
            $table->string('error_summary', 1000)->nullable();
            $table->string('cancellation_reason', 50)->nullable();
            $table->timestamps();

            $table->index(
                ['status', 'available_at', 'id'],
                'email_outbox_status_available_id_index',
            );
            $table->index(
                ['status', 'lease_expires_at', 'id'],
                'email_outbox_status_lease_expires_id_index',
            );
            $table->index(
                ['user_id', 'event_type', 'created_at'],
                'email_outbox_user_event_created_index',
            );
            $table->unique(
                ['idempotency_key_version', 'idempotency_key_hash'],
                'email_outbox_idem_version_hash_unique',
            );

            $table->foreign('user_id', 'email_outbox_user_id_foreign')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_outbox');
    }
};
