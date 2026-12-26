<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

#[FailOnUnknownFields]
class UpdateUserAvatarProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active' && $this->user()->hasPlatformRole('superadmin');
    }

    /** @return array<string, list<string|Rule>> */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(['preset', 'uploaded'])],
            'preset_key' => ['nullable', 'string', 'max:64'],
            'console_asset_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->input('kind') === 'preset' && $this->input('console_asset_id') !== null) {
                $validator->errors()->add('console_asset_id', 'Un avatar predeterminado no puede referenciar una imagen privada.');
            }

            if ($this->input('kind') === 'uploaded' && $this->input('preset_key') !== null) {
                $validator->errors()->add('preset_key', 'Una imagen subida no puede referenciar un avatar predeterminado.');
            }

        }];
    }
}
