<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OvertimeRequestInput;
use App\Http\Resources\Api\V1\OvertimeResource;
use App\Models\User;
use App\Services\Overtime\OvertimeService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EmployeeOvertimeController extends Controller
{
    public function __construct(
        private readonly OvertimeService $service,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return OvertimeResource::collection($this->service->employeeRequests($this->tenantContext->current(), $actor, $request->query()));
    }

    public function store(OvertimeRequestInput $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return (new OvertimeResource($this->service->create($this->tenantContext->current(), $actor, $request->validated(), false)))
            ->response()->setStatusCode(201);
    }

    public function show(Request $request, string $overtime): OvertimeResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new OvertimeResource($this->service->employeeRequest($this->tenantContext->current(), $actor, $overtime));
    }

    public function cancel(Request $request, string $overtime): OvertimeResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return new OvertimeResource($this->service->cancel($this->tenantContext->current(), $actor, $overtime, false));
    }
}
