<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LeaveDecisionRequest;
use App\Http\Requests\Api\V1\ReassignLeaveApproverRequest;
use App\Http\Resources\Api\V1\OwnerLeaveRequestResource;
use App\Models\User;
use App\Services\Leave\LeaveRequestService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveApprovalController extends Controller
{
    public function __construct(
        private readonly LeaveRequestService $service,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return OwnerLeaveRequestResource::collection(
            $this->service->ownerRequests($this->tenantContext->current(), $request->query()),
        )->response()->header('Cache-Control', 'private, no-store');
    }

    public function show(string $leaveRequest): JsonResponse
    {
        return (new OwnerLeaveRequestResource(
            $this->service->ownerRequest($this->tenantContext->current(), $leaveRequest),
        ))->response()->header('Cache-Control', 'private, no-store');
    }

    public function decide(LeaveDecisionRequest $request, string $leaveRequest): OwnerLeaveRequestResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new OwnerLeaveRequestResource($this->service->decide(
            $actor,
            $this->tenantContext->current(),
            $leaveRequest,
            $request->validated(),
        ));
    }

    public function reassign(
        ReassignLeaveApproverRequest $request,
        string $leaveRequest,
        int $stepOrder,
    ): OwnerLeaveRequestResource {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new OwnerLeaveRequestResource($this->service->reassignApprover(
            $actor,
            $this->tenantContext->current(),
            $leaveRequest,
            $stepOrder,
            (int) $request->validated('expected_approver_user_id'),
            (int) $request->validated('approver_user_id'),
        ));
    }
}
