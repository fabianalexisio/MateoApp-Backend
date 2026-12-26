<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SchoolResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'code' => $this->code,
            'slug' => $this->slug,
            'name' => $this->name,
            'country_code' => $this->country_code,
            'rbd' => $this->rbd,
            'commune' => $this->whenLoaded('institutionalProfile', fn () => $this->institutionalProfile?->commune),
            'status' => $this->status,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
