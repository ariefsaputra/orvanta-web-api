<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\WorkLocationRequest;
use App\Http\Resources\Api\V1\WorkLocationResource;
use App\Services\HrCore\OrganizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class WorkLocationController extends Controller
{
    public function __construct(private readonly OrganizationService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return WorkLocationResource::collection($this->service->workLocations($request->query()));
    }

    public function store(WorkLocationRequest $request): JsonResponse
    {
        return (new WorkLocationResource($this->service->createWorkLocation($request->validated())))
            ->response($request)->setStatusCode(201);
    }

    public function show(string $workLocation): WorkLocationResource
    {
        return new WorkLocationResource($this->service->workLocation($workLocation));
    }

    public function update(WorkLocationRequest $request, string $workLocation): WorkLocationResource
    {
        return new WorkLocationResource($this->service->updateWorkLocation($workLocation, $request->validated()));
    }

    public function destroy(string $workLocation): Response
    {
        $this->service->updateWorkLocation($workLocation, ['is_active' => false]);

        return response()->noContent();
    }
}
