<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('attendance_photos', function (Blueprint $table): void {
            $table->index('storage_path', 'attendance_photos_storage_path_index');
        });

        Schema::create('attendance_photo_cleanup_intents', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('storage_path', 255)->unique('attendance_cleanup_path_unique');
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->dateTime('last_failed_at', 6)->nullable();
            $table->timestamps(6);
            $table->index(['last_failed_at', 'created_at'], 'attendance_cleanup_retry_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('attendance_photo_cleanup_intents')->exists()) {
            throw new LogicException('Cannot roll back while attendance photo cleanup intents exist.');
        }

        Schema::dropIfExists('attendance_photo_cleanup_intents');
        Schema::table('attendance_photos', function (Blueprint $table): void {
            $table->dropIndex('attendance_photos_storage_path_index');
        });
    }
};
