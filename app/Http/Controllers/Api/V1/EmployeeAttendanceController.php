<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ClockCommandRequest;
use App\Http\Resources\Api\V1\AttendanceRecordResource;
use App\Http\Resources\Api\V1\AttendanceTodayResource;
use App\Models\User;
use App\Services\Attendance\AttendanceCommandService;
use App\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class EmployeeAttendanceController extends Controller
{
    public function today(
        Request $request,
        TenantContext $tenantContext,
        AttendanceCommandService $attendance,
    ): JsonResponse {
        $result = $attendance->today(
            $this->user($request),
            $tenantContext->current(),
            Carbon::now('UTC')->toDateTimeImmutable(),
        );

        return (new AttendanceTodayResource($result))
            ->response()
            ->header('Cache-Control', 'private, no-store');
    }

    public function clockIn(
        ClockCommandRequest $request,
        TenantContext $tenantContext,
        AttendanceCommandService $attendance,
    ): JsonResponse {
        $result = $attendance->clockIn(
            $this->user($request),
            $tenantContext->current(),
            $request->validated(),
            $this->selfie($request),
            (string) $request->header('Idempotency-Key', ''),
        );

        return response()->json($result['body'], $result['status'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function clockOut(
        ClockCommandRequest $request,
        TenantContext $tenantContext,
        AttendanceCommandService $attendance,
    ): JsonResponse {
        $result = $attendance->clockOut(
            $this->user($request),
            $tenantContext->current(),
            $request->validated(),
            $this->selfie($request),
            (string) $request->header('Idempotency-Key', ''),
        );

        return response()->json($result['body'], $result['status'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(
        Request $request,
        TenantContext $tenantContext,
        AttendanceCommandService $attendance,
    ): JsonResponse {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'status' => [
                'sometimes',
                'string',
                'in:scheduled,clocked_in,completed,absent,missing_clock_out',
            ],
        ]);
        if (isset($filters['from'], $filters['to'])) {
            if ($filters['from'] > $filters['to']) {
                throw ValidationException::withMessages([
                    'from' => ['The from date must be on or before the to date.'],
                ]);
            }
            if (Carbon::parse($filters['from'])->diffInDays(Carbon::parse($filters['to'])) > 93) {
                throw ValidationException::withMessages([
                    'to' => ['The attendance history date range may not exceed 93 days.'],
                ]);
            }
        }

        return AttendanceRecordResource::collection(
            $attendance->history(
                $this->user($request),
                $tenantContext->current(),
                $filters,
            ),
        )->response()->header('Cache-Control', 'private, no-store');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }

    private function selfie(ClockCommandRequest $request): UploadedFile
    {
        $file = $request->file('selfie');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages([
                'selfie' => ['A valid selfie image is required.'],
            ]);
        }

        return $file;
    }
}
