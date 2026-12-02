<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_types', function (Blueprint $table): void {
            $table->boolean('tracks_balance')->default(false);
        });

        Schema::create('leave_balances', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('employee_id');
            $table->uuid('leave_type_id');
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('allocated_days')->default(0);
            $table->unsignedInteger('reserved_days')->default(0);
            $table->unsignedInteger('used_days')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'leave_balances_tenant_id_unique');
            $table->unique(['tenant_id', 'employee_id', 'leave_type_id', 'year'], 'leave_balances_employee_type_year_unique');
            $table->foreign(['tenant_id', 'employee_id'], 'leave_balances_employee_fk')->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'leave_type_id'], 'leave_balances_type_fk')->references(['tenant_id', 'id'])->on('leave_types')->restrictOnDelete();
        });

        Schema::create('leave_balance_reservations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('leave_request_id');
            $table->uuid('leave_balance_id');
            $table->unsignedInteger('days');
            $table->enum('status', ['reserved', 'used', 'released']);
            $table->timestamps();
            $table->unique(['tenant_id', 'leave_request_id'], 'leave_balance_reservations_request_unique');
            $table->foreign(['tenant_id', 'leave_request_id'], 'leave_balance_reservations_request_fk')->references(['tenant_id', 'id'])->on('leave_requests')->restrictOnDelete();
            $table->foreign(['tenant_id', 'leave_balance_id'], 'leave_balance_reservations_balance_fk')->references(['tenant_id', 'id'])->on('leave_balances')->restrictOnDelete();
        });

        Schema::create('leave_balance_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('leave_balance_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->unsignedInteger('previous_allocation');
            $table->unsignedInteger('new_allocation');
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['tenant_id', 'leave_balance_id'], 'leave_balance_events_balance_fk')->references(['tenant_id', 'id'])->on('leave_balances')->restrictOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'], 'leave_balance_events_actor_fk')->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['leave_balance_events', 'leave_balance_reservations', 'leave_balances'] as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('Cannot roll back leave balances while balance data exists.');
            }
        }
        if (DB::table('leave_types')->where('tracks_balance', true)->exists()) {
            throw new LogicException('Cannot roll back leave balances while tracking is enabled.');
        }
        Schema::dropIfExists('leave_balance_events');
        Schema::dropIfExists('leave_balance_reservations');
        Schema::dropIfExists('leave_balances');
        Schema::table('leave_types', function (Blueprint $table): void {
            $table->dropColumn('tracks_balance');
        });
    }
};
