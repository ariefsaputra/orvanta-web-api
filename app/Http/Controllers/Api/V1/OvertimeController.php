<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OvertimeDecisionRequest;
use App\Http\Requests\Api\V1\OvertimeRequestInput;
use App\Http\Requests\Api\V1\OvertimeWorkflowRequest;
use App\Http\Resources\Api\V1\OvertimeWorkflowResource;
use App\Http\Resources\Api\V1\OwnerOvertimeResource;
use App\Models\User;
use App\Services\Overtime\OvertimeService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OvertimeController extends Controller
{
    public function __construct(
        private readonly OvertimeService $service,
        private readonly TenantContext $tenantContext,
    ) {}

    public function workflow(): OvertimeWorkflowResource
    {
        return new OvertimeWorkflowResource($this->service->workflow($this->tenantContext->current()));
    }

    public function updateWorkflow(OvertimeWorkflowRequest $request): OvertimeWorkflowResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new OvertimeWorkflowResource($this->service->replaceWorkflow(
            $this->tenantContext->current(), $actor, $request->validated('approver_user_ids'),
        ));
    }

    public function index(Request $request): JsonResponse
    {
        return OwnerOvertimeResource::collection($this->service->ownerRequests($this->tenantContext->current(), $request->query()))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function store(OvertimeRequestInput $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return (new OwnerOvertimeResource($this->service->create($this->tenantContext->current(), $actor, $request->validated(), true)))
            ->response()->setStatusCode(201);
    }

    public function show(string $overtime): JsonResponse
    {
        return (new OwnerOvertimeResource($this->service->ownerRequest($this->tenantContext->current(), $overtime)))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function decide(OvertimeDecisionRequest $request, string $overtime): OwnerOvertimeResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new OwnerOvertimeResource($this->service->decide($this->tenantContext->current(), $actor, $overtime, $request->validated()));
    }

    public function cancel(Request $request, string $overtime): OwnerOvertimeResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new OwnerOvertimeResource($this->service->cancel($this->tenantContext->current(), $actor, $overtime, true));
    }
}
