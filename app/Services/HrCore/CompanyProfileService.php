<?php

namespace App\Services\HrCore;

use App\Models\CompanyProfile;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CompanyProfileService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PrivateHrFileStorage $fileStorage,
    ) {}

    public function get(): CompanyProfile
    {
        return $this->profile()->load('tenant');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(array $attributes): CompanyProfile
    {
        return DB::transaction(function () use ($attributes): CompanyProfile {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($this->tenantContext->current()->id);
            $profile = CompanyProfile::query()->firstOrCreate(['tenant_id' => $tenant->id]);

            if (array_key_exists('company_name', $attributes)) {
                $tenant->name = $attributes['company_name'];
                $tenant->save();
                unset($attributes['company_name']);
            }

            $profile->fill($attributes)->save();

            return $profile->fresh()->load('tenant');
        });
    }

    public function storeLogo(UploadedFile $file): CompanyProfile
    {
        $profile = $this->profile();
        $path = $this->fileStorage->store($file, 'tenants/'.$profile->tenant_id.'/company');

        try {
            [$updatedProfile, $oldPath] = DB::transaction(function () use ($profile, $path): array {
                $profile = CompanyProfile::query()->where('tenant_id', $profile->tenant_id)->lockForUpdate()->firstOrFail();
                $oldPath = $profile->logo_path;
                $profile->logo_path = $path;
                $profile->save();

                return [$profile->fresh()->load('tenant'), $oldPath];
            });
        } catch (\Throwable $exception) {
            $this->fileStorage->delete($path);
            throw $exception;
        }

        if ($oldPath !== null && $oldPath !== $path) {
            $this->fileStorage->delete($oldPath);
        }

        return $updatedProfile;
    }

    public function deleteLogo(): CompanyProfile
    {
        $profile = $this->profile();
        $path = $profile->logo_path;
        $profile->logo_path = null;
        $profile->save();

        if ($path !== null) {
            $this->fileStorage->delete($path);
        }

        return $profile->fresh()->load('tenant');
    }

    public function logoPath(): string
    {
        $path = $this->profile()->logo_path;

        if ($path === null || ! Storage::disk('hr-private')->exists($path)) {
            abort(404, 'The company logo is not available.');
        }

        return $path;
    }

    private function profile(): CompanyProfile
    {
        return CompanyProfile::query()->firstOrCreate([
            'tenant_id' => $this->tenantContext->current()->id,
        ]);
    }
}
