<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CancelLeaveRequest;
use App\Http\Requests\Api\V1\CreateLeaveRequest;
use App\Http\Resources\Api\V1\LeaveRequestResource;
use App\Models\User;
use App\Services\Leave\LeaveRequestService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EmployeeLeaveRequestController extends Controller
{
    public function __construct(
        private readonly LeaveRequestService $service,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return LeaveRequestResource::collection($this->service->employeeRequests(
            $user,
            $this->tenantContext->current(),
            $request->query(),
        ));
    }

    public function store(CreateLeaveRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return (new LeaveRequestResource($this->service->create(
            $user,
            $this->tenantContext->current(),
            $request->validated(),
        )))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $leaveRequest): LeaveRequestResource
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return new LeaveRequestResource($this->service->employeeRequest(
            $user,
            $this->tenantContext->current(),
            $leaveRequest,
        ));
    }

    public function cancel(CancelLeaveRequest $request, string $leaveRequest): LeaveRequestResource
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return new LeaveRequestResource($this->service->cancel(
            $user,
            $this->tenantContext->current(),
            $leaveRequest,
        ));
    }
}
