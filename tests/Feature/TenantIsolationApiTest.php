<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantIsolationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_list_only_tenants_they_belong_to(): void
    {
        [$owner, $ownedTenant, $token] = $this->createTenantOwner();

        $additionalTenant = Tenant::factory()->create();
        $owner->tenants()->attach($additionalTenant->id, ['role' => 'member']);

        $otherUser = User::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $otherUser->tenants()->attach($otherTenant->id, ['role' => 'owner']);

        $response = $this->withToken($token)->getJson('/api/v1/tenants');

        $response->assertOk()
            ->assertJsonCount(2, 'data');

        $returnedTenantIds = array_column($response->json('data'), 'id');
        $this->assertContains($ownedTenant->id, $returnedTenantIds);
        $this->assertContains($additionalTenant->id, $returnedTenantIds);
        $this->assertNotContains($otherTenant->id, $returnedTenantIds);
    }

    public function test_revoked_memberships_are_not_listed_or_resolved(): void
    {
        [$owner, $tenant, $token] = $this->createTenantOwner();
        $owner->tenants()->updateExistingPivot($tenant->id, [
            'status' => 'revoked',
            'revoked_at' => now(),
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/tenants')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withToken($token)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/tenants/current')
            ->assertNotFound()
            ->assertJsonPath('message', 'Tenant not found.');

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'status' => 'revoked',
        ]);
    }

    public function test_status_migration_refuses_to_drop_revocation_history(): void
    {
        [$owner, $tenant] = $this->createTenantOwner();
        $owner->tenants()->updateExistingPivot($tenant->id, [
            'status' => 'revoked',
            'revoked_at' => now(),
        ]);
        $migration = require database_path(
            'migrations/2026_11_12_054051_add_account_and_membership_status_columns.php',
        );

        try {
            $migration->down();
            $this->fail('The migration must preserve non-active membership history.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Cannot roll back account and membership statuses while non-active state history exists.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'status' => 'revoked',
        ]);
    }

    public function test_active_tenant_context_requires_membership_in_the_selected_tenant(): void
    {
        [$owner, $ownedTenant, $token] = $this->createTenantOwner();
        $ownedTenantId = $ownedTenant->id;

        $additionalTenant = Tenant::factory()->create();
        $owner->tenants()->attach($additionalTenant->id, ['role' => 'member']);

        $otherUser = User::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $otherUser->tenants()->attach($otherTenant->id, ['role' => 'owner']);

        $this->withToken($token)
            ->withHeader('X-Tenant-ID', $ownedTenantId)
            ->getJson('/api/v1/tenants/current')
            ->assertOk()
            ->assertJsonPath('data.id', $ownedTenantId);

        $this->withToken($token)
            ->withHeader('X-Tenant-ID', $additionalTenant->id)
            ->getJson('/api/v1/tenants/current')
            ->assertOk()
            ->assertJsonPath('data.id', $additionalTenant->id);

        $this->withToken($token)
            ->withHeader('X-Tenant-ID', $otherTenant->id)
            ->getJson('/api/v1/tenants/current')
            ->assertNotFound()
            ->assertJsonPath('message', 'Tenant not found.');
    }

    public function test_active_tenant_context_requires_a_valid_tenant_header(): void
    {
        [, , $token] = $this->createTenantOwner();

        $this->withToken($token)
            ->getJson('/api/v1/tenants/current')
            ->assertBadRequest();

        $this->withToken($token)
            ->withHeader('X-Tenant-ID', 'not-a-uuid')
            ->getJson('/api/v1/tenants/current')
            ->assertBadRequest();
    }

    public function test_tenant_context_is_not_resolved_for_unauthenticated_requests(): void
    {
        $this->withHeader('X-Tenant-ID', '00000000-0000-4000-8000-000000000001')
            ->getJson('/api/v1/tenants/current')
            ->assertUnauthorized();
    }

    /**
     * @return array{User, Tenant, string}
     */
    private function createTenantOwner(): array
    {
        $owner = User::factory()->create();
        $tenant = Tenant::factory()->create();
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);

        return [$owner, $tenant, $owner->createToken('Test Device')->plainTextToken];
    }
}
