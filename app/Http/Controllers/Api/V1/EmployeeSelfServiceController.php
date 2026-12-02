<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CurrentEmployeeProfileResource;
use App\Http\Resources\Api\V1\EmployeeAccountLinkResource;
use App\Models\User;
use App\Services\Authentication\EmployeeInvitationException;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

class EmployeeSelfServiceController extends Controller
{
    public function profile(
        Request $request,
        TenantContext $tenantContext,
        EmployeeUserLinkService $links,
    ): CurrentEmployeeProfileResource {
        $link = $links->currentForUser($tenantContext->current(), $this->user($request));
        if ($link === null) {
            throw new EmployeeInvitationException(
                'EMPLOYEE_NOT_LINKED',
                404,
                'Employee profile is not available.',
            );
        }

        return new CurrentEmployeeProfileResource($link->employee);
    }

    public function accountLinkStatus(
        Request $request,
        TenantContext $tenantContext,
        EmployeeUserLinkService $links,
    ): EmployeeAccountLinkResource {
        $link = $links->currentForUser($tenantContext->current(), $this->user($request));
        if ($link === null) {
            throw new EmployeeInvitationException(
                'EMPLOYEE_NOT_LINKED',
                404,
                'Employee account link is not available.',
            );
        }

        return new EmployeeAccountLinkResource($link);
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
