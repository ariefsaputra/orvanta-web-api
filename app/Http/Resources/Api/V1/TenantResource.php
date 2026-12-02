<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TenantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'role' => $user
                ? $user->activeTenants()
                    ->where('tenants.id', $this->id)
                    ->first()
                    ?->pivot
                    ?->role
                : null,
        ];
    }
}
