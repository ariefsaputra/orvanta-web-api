<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmployeeAttendanceLocationAssignmentRequest;
use App\Http\Resources\Api\V1\EmployeeAssignmentResource;
use App\Services\HrCore\EmployeeAssignmentService;
use Illuminate\Http\JsonResponse;

class EmployeeAttendanceLocationAssignmentController extends Controller
{
    public function __construct(private readonly EmployeeAssignmentService $service) {}

    public function store(EmployeeAttendanceLocationAssignmentRequest $request, string $employee): JsonResponse
    {
        return (new EmployeeAssignmentResource($this->service->changeAttendanceLocation(
            $employee,
            $request->validated(),
            (string) $request->user()->getAuthIdentifier(),
        )))->response($request)->setStatusCode(201)->header('Cache-Control', 'private, no-store');
    }
}
