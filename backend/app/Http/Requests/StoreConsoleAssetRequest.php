<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreConsoleAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->status === 'active' && $this->user()->hasPlatformRole('superadmin');
    }

    /**
     * @return array<string, list<string|Rule>>
     */
    public function rules(): array
    {
        return [
            // SVG is deliberately excluded: it can carry active content. The
            // MIME check inspects file contents instead of trusting its name.
            'image' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
                Rule::dimensions()->maxWidth(4096)->maxHeight(4096),
            ],
        ];
    }

    /**
     * Laravel can otherwise expose untranslated validation keys such as
     * `validation.dimensions`. These messages are safe to display in the
     * Kotlin console and explain each independent image constraint.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'image.required' => 'Selecciona una imagen.',
            'image.image' => 'El archivo seleccionado no es una imagen válida.',
            'image.mimes' => 'Usa una imagen JPEG, PNG o WebP.',
            'image.max' => 'La imagen no puede superar 5 MB.',
            'image.dimensions' => 'La imagen no puede superar 4096 píxeles de ancho ni de alto.',
        ];
    }
}
