<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operational_notifications', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('employee_id');
            $table->unsignedBigInteger('recipient_user_id')->nullable();
            $table->string('recipient_role', 16);
            $table->string('event_type', 40);
            $table->uuid('subject_id');
            $table->json('details');
            $table->string('email_status', 16);
            $table->string('email_error_code', 64)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('email_sent_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'recipient_user_id', 'created_at'], 'op_notif_inbox_index');
            $table->index(['tenant_id', 'email_status', 'created_at'], 'op_notif_delivery_index');
            $table->foreign(['tenant_id', 'employee_id'], 'op_notif_employee_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'recipient_user_id'], 'op_notif_recipient_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('operational_notifications')->exists()) {
            throw new LogicException('Cannot roll back operational notifications while data exists.');
        }

        Schema::dropIfExists('operational_notifications');
    }
};
