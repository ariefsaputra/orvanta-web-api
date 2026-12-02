<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmployeeAssignmentRequest;
use App\Http\Resources\Api\V1\EmployeeAssignmentResource;
use App\Services\HrCore\EmployeeAssignmentService;
use Illuminate\Http\JsonResponse;

class EmployeeAssignmentController extends Controller
{
    public function __construct(private readonly EmployeeAssignmentService $service) {}

    public function index(string $employee): JsonResponse
    {
        return EmployeeAssignmentResource::collection($this->service->history($employee))
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function store(EmployeeAssignmentRequest $request, string $employee): JsonResponse
    {
        return (new EmployeeAssignmentResource($this->service->create(
            $employee,
            $request->validated(),
            (string) $request->user()->getAuthIdentifier(),
        )))->response($request)->setStatusCode(201);
    }
}
