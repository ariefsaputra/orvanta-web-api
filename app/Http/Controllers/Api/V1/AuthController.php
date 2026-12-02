<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Services\Authentication\AuthenticationService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, AuthenticationService $authentication): JsonResponse
    {
        $authentication->register($request->validated());

        return response()->json([
            'message' => 'If registration can be completed for this email, verification instructions will be sent.',
        ], 202);
    }

    public function login(LoginRequest $request, AuthenticationService $authentication): JsonResponse
    {
        $result = $authentication->login(
            $request->validated('email'),
            $request->validated('password'),
            $request->validated('device_name'),
        );

        return response()->json([
            'data' => [
                'user' => (new UserResource($result['user']))->resolve($request),
                'token' => $result['token'],
            ],
        ]);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $accessToken = $user instanceof User ? $user->currentAccessToken() : null;

        if (! $accessToken instanceof PersonalAccessToken) {
            throw new AuthenticationException('A personal access token is required.');
        }

        $accessToken->delete();

        return response()->json([], 204);
    }
}
