<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LeaveTypeRequest;
use App\Http\Resources\Api\V1\LeaveTypeResource;
use App\Models\User;
use App\Services\Leave\LeaveWorkflowService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LeaveTypeController extends Controller
{
    public function __construct(
        private readonly LeaveWorkflowService $service,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return LeaveTypeResource::collection(
            $this->service->leaveTypes($this->tenantContext->current(), $request->query()),
        );
    }

    public function activeForEmployee(Request $request): AnonymousResourceCollection
    {
        return LeaveTypeResource::collection(
            $this->service->activeLeaveTypes($this->tenantContext->current(), $request->query()),
        );
    }

    public function store(LeaveTypeRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return (new LeaveTypeResource($this->service->createLeaveType(
            $this->tenantContext->current(),
            $actor,
            $request->validated(),
        )))->response()->setStatusCode(201);
    }

    public function show(string $leaveType): LeaveTypeResource
    {
        return new LeaveTypeResource(
            $this->service->leaveType($this->tenantContext->current(), $leaveType),
        );
    }

    public function update(LeaveTypeRequest $request, string $leaveType): LeaveTypeResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new LeaveTypeResource($this->service->updateLeaveType(
            $this->tenantContext->current(),
            $actor,
            $leaveType,
            $request->validated(),
        ));
    }
}
