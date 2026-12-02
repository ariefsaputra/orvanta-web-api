<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AttendanceLocationSettingsRequest;
use App\Http\Resources\Api\V1\AttendanceLocationSettingResource;
use App\Services\Attendance\AttendanceSchedulingService;
use Illuminate\Http\JsonResponse;

class AttendanceLocationSettingsController extends Controller
{
    public function __construct(private readonly AttendanceSchedulingService $service) {}

    public function show(string $workLocation): AttendanceLocationSettingResource
    {
        return new AttendanceLocationSettingResource($this->service->locationSettings($workLocation));
    }

    public function update(
        AttendanceLocationSettingsRequest $request,
        string $workLocation,
    ): JsonResponse {
        return (new AttendanceLocationSettingResource(
            $this->service->saveLocationSettings($workLocation, $request->validated()),
        ))->response($request)->setStatusCode(200);
    }
}
