<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_user_links', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('employee_id');
            $table->unsignedBigInteger('user_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'employee_user_links_tenant_id_unique');
            $table->uuid('active_employee_id')
                ->nullable()
                ->storedAs('CASE WHEN revoked_at IS NULL AND effective_to IS NULL THEN employee_id ELSE NULL END');
            $table->unsignedBigInteger('active_user_id')
                ->nullable()
                ->storedAs('CASE WHEN revoked_at IS NULL AND effective_to IS NULL THEN user_id ELSE NULL END');
            $table->unique(
                ['tenant_id', 'active_employee_id'],
                'employee_user_links_active_employee_unique',
            );
            $table->unique(
                ['tenant_id', 'active_user_id'],
                'employee_user_links_active_user_unique',
            );
            $table->index(
                ['tenant_id', 'employee_id', 'effective_from', 'effective_to'],
                'employee_user_links_employee_effective_index',
            );
            $table->index(
                ['tenant_id', 'user_id', 'effective_from', 'effective_to'],
                'employee_user_links_user_effective_index',
            );

            $table->foreign(['tenant_id', 'employee_id'], 'employee_user_links_employee_fk')
                ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'employee_user_links_membership_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_user_id'], 'employee_user_links_creator_membership_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('employee_user_links')->exists()) {
            throw new LogicException(
                'Cannot roll back employee account links while link history exists.',
            );
        }

        Schema::dropIfExists('employee_user_links');
    }
};
