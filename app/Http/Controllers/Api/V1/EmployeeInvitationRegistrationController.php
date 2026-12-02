<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AcceptEmployeeInvitationRequest;
use App\Http\Requests\Api\V1\RegisterFromEmployeeInvitationRequest;
use App\Http\Resources\Api\V1\EmployeeInvitationResource;
use App\Models\User;
use App\Services\Authentication\EmployeeInvitationService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;

class EmployeeInvitationRegistrationController extends Controller
{
    public function register(
        RegisterFromEmployeeInvitationRequest $request,
        EmployeeInvitationService $invitations,
        string $invitation,
    ): JsonResponse {
        $data = $request->validated();
        $invitations->registerFromInvitation(
            $invitation,
            $data['invitation_token'],
            $data['name'],
            $data['password'],
        );

        return response()->json([
            'message' => 'If registration can be completed for this email, verification instructions will be sent.',
        ], JsonResponse::HTTP_ACCEPTED);
    }

    public function accept(
        AcceptEmployeeInvitationRequest $request,
        EmployeeInvitationService $invitations,
        string $invitation,
    ): EmployeeInvitationResource {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return new EmployeeInvitationResource($invitations->accept(
            $invitation,
            $request->validated('invitation_token'),
            $user,
        ));
    }
}
