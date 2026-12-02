<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AttendancePolicyRequest;
use App\Http\Resources\Api\V1\AttendancePolicyResource;
use App\Models\User;
use App\Services\Attendance\AttendancePolicyService;
use App\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;

class AttendancePolicyController extends Controller
{
    public function show(
        TenantContext $tenantContext,
        AttendancePolicyService $policies,
    ): JsonResponse {
        return response()->json([
            'data' => (new AttendancePolicyResource(
                $policies->forTenant($tenantContext->current()),
            ))->resolve(),
        ]);
    }

    public function update(
        AttendancePolicyRequest $request,
        TenantContext $tenantContext,
        AttendancePolicyService $policies,
    ): JsonResponse {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return response()->json([
            'data' => (new AttendancePolicyResource($policies->update(
                $tenantContext->current(),
                $user,
                $request->validated(),
            )))->resolve(),
        ]);
    }
}
