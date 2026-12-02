<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CreateEmployeeInvitationRequest;
use App\Http\Resources\Api\V1\EmployeeInvitationResource;
use App\Models\EmployeeInvitation;
use App\Models\User;
use App\Services\Authentication\EmployeeInvitationService;
use App\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class EmployeeInvitationController extends Controller
{
    public function index(
        Request $request,
        TenantContext $tenantContext,
    ): AnonymousResourceCollection {
        $perPage = filter_var($request->query('per_page', 20), FILTER_VALIDATE_INT);

        if (! is_int($perPage) || $perPage < 1 || $perPage > 100) {
            throw new UnprocessableEntityHttpException('The per_page parameter must be between 1 and 100.');
        }

        return EmployeeInvitationResource::collection(
            EmployeeInvitation::query()
                ->where('tenant_id', $tenantContext->current()->getKey())
                ->orderByDesc('created_at')
                ->paginate($perPage),
        );
    }

    public function store(
        CreateEmployeeInvitationRequest $request,
        TenantContext $tenantContext,
        EmployeeInvitationService $invitations,
    ): JsonResponse {
        return (new EmployeeInvitationResource($invitations->create(
            $tenantContext->current(),
            $request->validated('employee_id'),
            $this->user($request),
        )))->response()->setStatusCode(JsonResponse::HTTP_ACCEPTED);
    }

    public function show(
        TenantContext $tenantContext,
        string $invitation,
    ): EmployeeInvitationResource {
        $model = EmployeeInvitation::query()
            ->where('tenant_id', $tenantContext->current()->getKey())
            ->whereKey($invitation)
            ->firstOrFail();

        return new EmployeeInvitationResource($model);
    }

    public function resend(
        Request $request,
        TenantContext $tenantContext,
        EmployeeInvitationService $invitations,
        string $invitation,
    ): JsonResponse {
        return (new EmployeeInvitationResource($invitations->resend(
            $tenantContext->current(),
            $invitation,
            $this->user($request),
        )))->response()->setStatusCode(JsonResponse::HTTP_ACCEPTED);
    }

    public function cancel(
        Request $request,
        TenantContext $tenantContext,
        EmployeeInvitationService $invitations,
        string $invitation,
    ): EmployeeInvitationResource {
        return new EmployeeInvitationResource($invitations->cancel(
            $tenantContext->current(),
            $invitation,
            $this->user($request),
        ));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }
}
