<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantContext
{
    public function __construct(private TenantContext $tenantContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $request->header('X-Tenant-ID');

        if ($tenantId === null || ! Str::isUuid($tenantId)) {
            return response()->json(['message' => 'A valid X-Tenant-ID header is required.'], 400);
        }

        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $tenant = $user->activeTenants()->whereKey($tenantId)->first();

        if ($tenant === null) {
            return response()->json(['message' => 'Tenant not found.'], 404);
        }

        $this->tenantContext->set($tenant);

        return $next($request);
    }
}
