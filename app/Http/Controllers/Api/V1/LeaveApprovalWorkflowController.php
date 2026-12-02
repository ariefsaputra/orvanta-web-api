<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LeaveApprovalWorkflowRequest;
use App\Http\Resources\Api\V1\LeaveApprovalWorkflowResource;
use App\Models\User;
use App\Services\Leave\LeaveWorkflowService;
use App\Tenancy\TenantContext;

class LeaveApprovalWorkflowController extends Controller
{
    public function __construct(
        private readonly LeaveWorkflowService $service,
        private readonly TenantContext $tenantContext,
    ) {}

    public function show(): LeaveApprovalWorkflowResource
    {
        return new LeaveApprovalWorkflowResource(
            $this->service->workflow($this->tenantContext->current()),
        );
    }

    public function update(LeaveApprovalWorkflowRequest $request): LeaveApprovalWorkflowResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new LeaveApprovalWorkflowResource($this->service->replaceWorkflow(
            $this->tenantContext->current(),
            $actor,
            $request->validated('approver_user_ids'),
        ));
    }
}
