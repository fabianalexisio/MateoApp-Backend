<?php

namespace App\Http\Requests;

use App\Rules\ChileanRut;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

#[FailOnUnknownFields]
class UpdateSchoolInstitutionalProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active' && $this->user()->hasPlatformRole('superadmin');
    }

    /** @return array<string, list<string|Rule|ChileanRut>> */
    public function rules(): array
    {
        return [
            'dependency' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('chile-school-profile.dependencies', [])))],
            'maintainer_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'maintainer_type' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('chile-school-profile.maintainer_types', [])))],
            'maintainer_rut' => ['sometimes', 'nullable', 'string', 'max:16', new ChileanRut],
            'region_code' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('chile-school-profile.regions', [])))],
            'commune' => ['sometimes', 'nullable', 'string', 'max:120'],
            'address_line' => ['sometimes', 'nullable', 'string', 'max:160'],
            'address_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'address_complement' => ['sometimes', 'nullable', 'string', 'max:160'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\\+?[0-9() .-]{6,30}$/'],
            'contact_email' => ['sometimes', 'nullable', 'email:rfc', 'max:254'],
            'website_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (array_keys($this->rules()) as $field) {
            if (! $this->has($field)) {
                continue;
            }

            $value = $this->input($field);
            $normalized[$field] = is_string($value) && trim($value) === '' ? null : $value;
        }

        if (is_string($normalized['maintainer_rut'] ?? null)
            && preg_match('/\A[0-9.\-kK]+\z/', $normalized['maintainer_rut'])) {
            $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $normalized['maintainer_rut']));
            $normalized['maintainer_rut'] = strlen($compact) > 1
                ? substr($compact, 0, -1).'-'.substr($compact, -1)
                : $compact;
        }

        $this->merge($normalized);
    }
}
