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
        Schema::table('email_outbox', function (Blueprint $table) {
            $table->unsignedBigInteger('queue_job_id')->nullable();
            $table->index(
                ['status', 'queued_at', 'id'],
                'email_outbox_status_queued_id_index',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('email_outbox', function (Blueprint $table) {
            $table->dropIndex('email_outbox_status_queued_id_index');
            $table->dropColumn('queue_job_id');
        });
    }
};
