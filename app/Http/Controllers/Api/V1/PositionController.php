<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PositionRequest;
use App\Http\Resources\Api\V1\PositionResource;
use App\Services\HrCore\OrganizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class PositionController extends Controller
{
    public function __construct(private readonly OrganizationService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return PositionResource::collection($this->service->positions($request->query()));
    }

    public function store(PositionRequest $request): JsonResponse
    {
        return (new PositionResource($this->service->createPosition($request->validated())))
            ->response($request)->setStatusCode(201);
    }

    public function show(string $position): PositionResource
    {
        return new PositionResource($this->service->position($position));
    }

    public function update(PositionRequest $request, string $position): PositionResource
    {
        return new PositionResource($this->service->updatePosition($position, $request->validated()));
    }

    public function destroy(string $position): Response
    {
        $this->service->updatePosition($position, ['is_active' => false]);

        return response()->noContent();
    }
}
