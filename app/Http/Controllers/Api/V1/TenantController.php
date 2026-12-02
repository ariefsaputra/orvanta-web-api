<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TenantResource;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TenantController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return TenantResource::collection(
            $request->user()->activeTenants()->orderBy('tenants.name')->paginate(),
        );
    }

    public function current(TenantContext $tenantContext): TenantResource
    {
        return new TenantResource($tenantContext->current());
    }
}
