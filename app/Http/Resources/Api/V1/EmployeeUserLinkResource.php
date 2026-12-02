<?php

namespace App\Http\Resources\Api\V1;

use App\Models\EmployeeUserLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeUserLinkResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var EmployeeUserLink $link */
        $link = $this->resource;

        return [
            'id' => (string) $link->getKey(),
            'employee_id' => (string) $link->employee_id,
            'status' => $link->revoked_at === null && $link->effective_to === null
                ? 'active'
                : ($link->revoked_at === null ? 'ended' : 'revoked'),
            'effective_from' => $link->effective_from?->toDateString(),
            'effective_to' => $link->effective_to?->toDateString(),
            'revoked_at' => $link->revoked_at?->toISOString(),
        ];
    }
}
