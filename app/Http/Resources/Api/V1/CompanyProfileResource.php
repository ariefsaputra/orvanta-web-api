<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompanyProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'company_name' => $this->tenant?->name,
            'company_code' => $this->company_code,
            'legal_name' => $this->legal_name,
            'address' => $this->address,
            'email' => $this->email,
            'phone' => $this->phone,
            'industry' => $this->industry,
            'business_type' => $this->business_type,
            'company_status' => $this->company_status,
            'timezone' => $this->timezone,
            'has_logo' => filled($this->logo_path),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
