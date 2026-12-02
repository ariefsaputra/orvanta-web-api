<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\DepartmentRequest;
use App\Http\Resources\Api\V1\DepartmentResource;
use App\Services\HrCore\OrganizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class DepartmentController extends Controller
{
    public function __construct(private readonly OrganizationService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return DepartmentResource::collection($this->service->departments($request->query()));
    }

    public function store(DepartmentRequest $request): JsonResponse
    {
        return (new DepartmentResource($this->service->createDepartment($request->validated())))
            ->response($request)->setStatusCode(201);
    }

    public function show(string $department): DepartmentResource
    {
        return new DepartmentResource($this->service->department($department));
    }

    public function update(DepartmentRequest $request, string $department): DepartmentResource
    {
        return new DepartmentResource($this->service->updateDepartment($department, $request->validated()));
    }

    public function destroy(string $department): Response
    {
        $this->service->updateDepartment($department, ['is_active' => false]);

        return response()->noContent();
    }
}
