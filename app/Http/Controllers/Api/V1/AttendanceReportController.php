<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AttendanceReportRequest;
use App\Http\Resources\Api\V1\OwnerAttendanceReportResource;
use App\Models\User;
use App\Services\Attendance\AttendanceReportService;
use Illuminate\Http\JsonResponse;

class AttendanceReportController extends Controller
{
    public function index(AttendanceReportRequest $request, AttendanceReportService $service): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return OwnerAttendanceReportResource::collection($service->records($user, $request->validated()))
            ->response()->header('Cache-Control', 'private, no-store');
    }
}
