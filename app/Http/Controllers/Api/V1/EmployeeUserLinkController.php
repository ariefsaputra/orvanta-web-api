<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RevokeEmployeeUserLinkRequest;
use App\Http\Resources\Api\V1\EmployeeUserLinkResource;
use App\Models\User;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;

class EmployeeUserLinkController extends Controller
{
    public function revoke(
        RevokeEmployeeUserLinkRequest $request,
        TenantContext $tenantContext,
        EmployeeUserLinkService $links,
        string $link,
    ): EmployeeUserLinkResource {
        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $data = $request->validated();

        return new EmployeeUserLinkResource($links->revoke(
            $tenantContext->current(),
            $link,
            $actor,
            $data['reason'],
        ));
    }
}
