<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AttendanceDefaultConfigurationRequest;
use App\Http\Resources\Api\V1\AttendanceDefaultConfigurationResource;
use App\Models\User;
use App\Services\Attendance\AttendanceDefaultConfigurationService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;

class AttendanceDefaultConfigurationController extends Controller
{
    public function index(AttendanceDefaultConfigurationService $configurations): JsonResponse
    {
        $overview = $configurations->overview();

        return response()->json([
            'data' => [
                'active' => $overview['active'] === null
                    ? null
                    : (new AttendanceDefaultConfigurationResource($overview['active']))->resolve(),
                'upcoming' => $overview['upcoming'] === null
                    ? null
                    : (new AttendanceDefaultConfigurationResource($overview['upcoming']))->resolve(),
                'next_effective_from' => $overview['next_effective_from'],
            ],
        ]);
    }

    public function store(
        AttendanceDefaultConfigurationRequest $request,
        AttendanceDefaultConfigurationService $configurations,
    ): JsonResponse {
        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        return (new AttendanceDefaultConfigurationResource(
            $configurations->create($request->validated(), $actor),
        ))->response($request)->setStatusCode(201);
    }
}
