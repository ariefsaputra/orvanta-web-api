<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\EmployeeScheduleAssignmentRequest;
use App\Http\Resources\Api\V1\EmployeeScheduleAssignmentResource;
use App\Models\User;
use App\Services\Attendance\AttendanceSchedulingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EmployeeScheduleAssignmentController extends Controller
{
    public function __construct(private readonly AttendanceSchedulingService $service) {}

    public function index(Request $request, string $employee): AnonymousResourceCollection
    {
        return EmployeeScheduleAssignmentResource::collection(
            $this->service->scheduleAssignmentHistory($employee, $request->query()),
        );
    }

    public function store(
        EmployeeScheduleAssignmentRequest $request,
        string $employee,
    ): JsonResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return (new EmployeeScheduleAssignmentResource($this->service->assignSchedule(
            $employee,
            $request->validated(),
            $actor,
        )))->response($request)->setStatusCode(201);
    }
}
