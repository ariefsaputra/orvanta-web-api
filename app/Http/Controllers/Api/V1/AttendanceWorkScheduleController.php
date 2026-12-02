<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AttendanceWorkScheduleRequest;
use App\Http\Resources\Api\V1\AttendanceWorkScheduleResource;
use App\Services\Attendance\AttendanceSchedulingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AttendanceWorkScheduleController extends Controller
{
    public function __construct(private readonly AttendanceSchedulingService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return AttendanceWorkScheduleResource::collection($this->service->schedules($request->query()));
    }

    public function store(AttendanceWorkScheduleRequest $request): JsonResponse
    {
        return (new AttendanceWorkScheduleResource($this->service->createSchedule($request->validated())))
            ->response($request)->setStatusCode(201);
    }

    public function show(string $schedule): AttendanceWorkScheduleResource
    {
        return new AttendanceWorkScheduleResource($this->service->schedule($schedule));
    }

    public function update(
        AttendanceWorkScheduleRequest $request,
        string $schedule,
    ): AttendanceWorkScheduleResource {
        return new AttendanceWorkScheduleResource(
            $this->service->updateSchedule($schedule, $request->validated()),
        );
    }
}
