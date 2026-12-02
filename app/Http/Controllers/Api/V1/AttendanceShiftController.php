<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AttendanceShiftRequest;
use App\Http\Resources\Api\V1\AttendanceShiftResource;
use App\Services\Attendance\AttendanceSchedulingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AttendanceShiftController extends Controller
{
    public function __construct(private readonly AttendanceSchedulingService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return AttendanceShiftResource::collection($this->service->shifts($request->query()));
    }

    public function store(AttendanceShiftRequest $request): JsonResponse
    {
        return (new AttendanceShiftResource($this->service->createShift($request->validated())))
            ->response($request)->setStatusCode(201);
    }

    public function show(string $shift): AttendanceShiftResource
    {
        return new AttendanceShiftResource($this->service->shift($shift));
    }

    public function update(AttendanceShiftRequest $request, string $shift): AttendanceShiftResource
    {
        return new AttendanceShiftResource(
            $this->service->updateShift($shift, $request->validated()),
        );
    }
}
