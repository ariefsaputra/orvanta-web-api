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
        Schema::table('users', function (Blueprint $table): void {
            $table->string('account_status', 20)->default('active');
            $table->index('account_status', 'users_account_status_index');
        });

        Schema::table('tenant_memberships', function (Blueprint $table): void {
            $table->string('status', 20)->default('active');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->index(
                ['user_id', 'status', 'tenant_id'],
                'tenant_memberships_user_status_tenant_index',
            );
        });

        DB::table('users')->whereNull('account_status')->update(['account_status' => 'active']);
        DB::table('tenant_memberships')->whereNull('status')->update(['status' => 'active']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasDisabledUsers = DB::table('users')
            ->where('account_status', '!=', 'active')
            ->exists();
        $hasRevokedMemberships = DB::table('tenant_memberships')
            ->where('status', '!=', 'active')
            ->orWhereNotNull('revoked_at')
            ->orWhereNotNull('revoked_by_user_id')
            ->exists();

        if ($hasDisabledUsers || $hasRevokedMemberships) {
            throw new LogicException(
                'Cannot roll back account and membership statuses while non-active state history exists.',
            );
        }

        Schema::table('tenant_memberships', function (Blueprint $table): void {
            $table->dropForeign(['revoked_by_user_id']);
            $table->dropIndex('tenant_memberships_user_status_tenant_index');
            $table->dropColumn(['status', 'revoked_at', 'revoked_by_user_id']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex('users_account_status_index');
            $table->dropColumn('account_status');
        });
    }
};
