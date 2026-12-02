<?php

namespace App\Http\Resources\Api\V1;

use App\Models\EmployeeUserLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeAccountLinkResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var EmployeeUserLink $link */
        $link = $this->resource;

        return [
            'status' => $link->isActive() ? 'active' : 'inactive',
            'effective_from' => $link->effective_from?->toDateString(),
        ];
    }
}
