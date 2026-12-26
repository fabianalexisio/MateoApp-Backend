<?php

namespace App\Http\Requests;

class StoreSchoolAssetRequest extends StoreConsoleAssetRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active';
    }
}
