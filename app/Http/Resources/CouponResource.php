<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CouponResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'type' => $this->type,
            'value' => $this->value,
            'billing_cycles' => $this->billing_cycles,
            'max_uses' => $this->max_uses,
            'max_uses_per_user' => $this->max_uses_per_user,
            'client_restriction' => $this->client_restriction,
            'total_uses' => $this->total_uses,
            'start_at' => $this->start_at,
            'expires_at' => $this->expires_at,
            'packages' => PackageResource::collection($this->whenLoaded('packages')),
            'tlds' => TldResource::collection($this->whenLoaded('tlds')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
