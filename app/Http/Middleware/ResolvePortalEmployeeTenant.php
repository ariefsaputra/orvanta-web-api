<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ResolvePortalEmployeeTenant
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && $user->hasVerifiedEmail(), 403);
        abort_unless(is_string($request->route('tenant')) && Str::isUuid($request->route('tenant')), 404);

        $tenant = $user->activeTenants()
            ->wherePivotIn('role', ['owner', 'hr'])
            ->whereKey($request->route('tenant'))
            ->firstOrFail();
        $this->tenantContext->set($tenant);

        return $next($request);
    }
}
