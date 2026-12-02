<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CompanyLogoRequest;
use App\Http\Requests\Api\V1\CompanyProfileRequest;
use App\Http\Resources\Api\V1\CompanyProfileResource;
use App\Services\HrCore\CompanyProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class CompanyProfileController extends Controller
{
    public function __construct(private readonly CompanyProfileService $service) {}

    public function show(Request $request): JsonResponse
    {
        return (new CompanyProfileResource($this->service->get()))
            ->response($request)
            ->setStatusCode(200);
    }

    public function update(CompanyProfileRequest $request): CompanyProfileResource
    {
        return new CompanyProfileResource($this->service->update($request->validated()));
    }

    public function storeLogo(CompanyLogoRequest $request): CompanyProfileResource
    {
        return new CompanyProfileResource($this->service->storeLogo($request->file('file')));
    }

    public function downloadLogo()
    {
        return Storage::disk('hr-private')->download(
            $this->service->logoPath(),
            'company-logo',
            ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'],
        );
    }

    public function deleteLogo(): CompanyProfileResource
    {
        return new CompanyProfileResource($this->service->deleteLogo());
    }
}
