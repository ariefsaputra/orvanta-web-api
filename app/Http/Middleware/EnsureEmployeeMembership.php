<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEmployeeMembership
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly EmployeeUserLinkService $links,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenant = $this->tenantContext->current();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], Response::HTTP_UNAUTHORIZED);
        }

        $link = $this->links->currentForUser($tenant, $user);
        if ($link === null) {
            return response()->json([
                'message' => 'An active employee membership and account link are required.',
                'code' => 'EMPLOYEE_MEMBERSHIP_REQUIRED',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
