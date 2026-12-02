<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LeaveBalanceRequest;
use App\Http\Resources\Api\V1\LeaveBalanceResource;
use App\Models\User;
use App\Services\Leave\LeaveBalanceService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LeaveBalanceController extends Controller
{
    public function __construct(
        private readonly LeaveBalanceService $service,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(string $employee): AnonymousResourceCollection
    {
        return LeaveBalanceResource::collection($this->service->ownerBalances($this->tenantContext->current(), $employee));
    }

    public function mine(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return LeaveBalanceResource::collection($this->service->employeeBalances($this->tenantContext->current(), $user));
    }

    public function allocate(LeaveBalanceRequest $request, string $employee, string $leaveType, string $year): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return (new LeaveBalanceResource($this->service->allocate(
            $this->tenantContext->current(), $actor, $employee, $leaveType,
            (int) $request->validated('year'), (int) $request->validated('allocated_days'),
        )))->response()->setStatusCode(200);
    }
}
