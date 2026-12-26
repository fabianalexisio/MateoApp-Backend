<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SchoolInstitutionalProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'dependency' => $this->dependency,
            'maintainer_name' => $this->maintainer_name,
            'maintainer_type' => $this->maintainer_type,
            'maintainer_rut' => $this->maintainer_rut,
            'region_code' => $this->region_code,
            'commune' => $this->commune,
            'address_line' => $this->address_line,
            'address_number' => $this->address_number,
            'address_complement' => $this->address_complement,
            'phone' => $this->phone,
            'contact_email' => $this->contact_email,
            'website_url' => $this->website_url,
        ];
    }
}
