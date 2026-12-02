<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_profiles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->foreignUuid('tenant_id')->primary()->constrained('tenants')->cascadeOnDelete();
            $table->string('company_code', 50)->nullable();
            $table->string('legal_name')->nullable();
            $table->text('address')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('industry', 100)->nullable();
            $table->string('business_type', 100)->nullable();
            $table->string('company_status', 20)->default('active');
            $table->string('timezone', 64)->default('UTC');
            $table->string('logo_path')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'company_code'], 'company_profiles_tenant_code_unique');
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->text('description')->nullable();
            $table->uuid('parent_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'id'], 'departments_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'departments_tenant_code_unique');
            $table->index(['tenant_id', 'is_active', 'name'], 'departments_tenant_active_name_index');
            $table->foreign(['tenant_id', 'parent_id'], 'departments_parent_tenant_foreign')
                ->references(['tenant_id', 'id'])
                ->on('departments')
                ->restrictOnDelete();
        });

        Schema::create('positions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->text('description')->nullable();
            $table->uuid('department_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'id'], 'positions_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'positions_tenant_code_unique');
            $table->index(['tenant_id', 'is_active', 'name'], 'positions_tenant_active_name_index');
            $table->foreign(['tenant_id', 'department_id'], 'positions_department_tenant_foreign')
                ->references(['tenant_id', 'id'])
                ->on('departments')
                ->restrictOnDelete();
        });

        Schema::create('work_locations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->text('address')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('geofence_radius_meters')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'id'], 'work_locations_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'work_locations_tenant_code_unique');
            $table->index(['tenant_id', 'is_active', 'name'], 'work_locations_tenant_active_name_index');
        });

        DB::table('tenants')->orderBy('id')->chunkById(100, function ($tenants): void {
            foreach ($tenants as $tenant) {
                DB::table('company_profiles')->insertOrIgnore([
                    'tenant_id' => $tenant->id,
                    'company_status' => 'active',
                    'timezone' => 'UTC',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_locations');
        Schema::dropIfExists('positions');
        Schema::dropIfExists('departments');
        Schema::dropIfExists('company_profiles');
    }
};
