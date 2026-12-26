<?php

namespace App\Http\Requests;

use App\Models\UserConsoleAsset;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

#[FailOnUnknownFields]
class UpdateDashboardPreferencesRequest extends FormRequest
{
    /** @var list<string> */
    private const WIDGET_KEYS = ['analog_clock', 'digital_clock', 'notes'];

    /** @var list<string> */
    private const NOTE_COLORS = ['yellow', 'coral', 'blue', 'green', 'purple'];

    protected function prepareForValidation(): void
    {
        $notes = $this->input('notes');

        if (! is_array($notes) || ! is_array($notes['notes'] ?? null)) {
            return;
        }

        // The global Laravel middleware represents an empty JSON string as
        // null. A blank dashboard note is intentional, so restore its stable
        // API representation before applying the string validation rule.
        $notes['notes'] = array_map(static function (mixed $note): mixed {
            if (is_array($note) && array_key_exists('content', $note) && $note['content'] === null) {
                $note['content'] = '';
            }

            return $note;
        }, $notes['notes']);

        $this->merge(['notes' => $notes]);
    }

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
            // Version 1 is accepted only as a compatibility input while old
            // clients are being replaced. The controller normalizes it to v2.
            'schema_version' => ['required', 'integer', 'in:1,2'],
            'widgets' => ['required', 'array:enabled,placements'],
            'widgets.enabled' => ['required', 'array', 'max:3'],
            'widgets.enabled.*' => ['required', 'string', Rule::in(self::WIDGET_KEYS), 'distinct'],
            // An empty placement map is meaningful: it asks the dashboard to
            // use its default grid locations rather than being invalid input.
            'widgets.placements' => ['present', 'array:analog_clock,digital_clock,notes'],
            'widgets.placements.analog_clock' => ['nullable', 'array:column,row,column_span,row_span'],
            'widgets.placements.digital_clock' => ['nullable', 'array:column,row,column_span,row_span'],
            'widgets.placements.notes' => ['nullable', 'array:column,row,column_span,row_span'],
            'widgets.placements.*.column' => ['required_with:widgets.placements.*', 'integer', 'min:0', 'max:100'],
            'widgets.placements.*.row' => ['required_with:widgets.placements.*', 'integer', 'min:0', 'max:100'],
            'widgets.placements.*.column_span' => ['required_with:widgets.placements.*', 'integer', 'min:1', 'max:12'],
            'widgets.placements.*.row_span' => ['required_with:widgets.placements.*', 'integer', 'min:1', 'max:24'],
            'notes' => ['required', 'array:notes,active_id,stacked'],
            'notes.notes' => ['required', 'array', 'min:1', 'max:10'],
            'notes.notes.*' => ['required', 'array:id,content,color,grid_column,grid_row'],
            'notes.notes.*.id' => ['required', 'string', 'max:120', 'regex:/\A[a-zA-Z0-9-]+\z/'],
            // An empty note is the valid initial state shown by the shared
            // Mateo dashboard. `prepareForValidation` preserves it as an
            // empty string while still requiring the field to exist.
            'notes.notes.*.content' => ['present', 'string', 'max:1200'],
            'notes.notes.*.color' => ['required', 'string', Rule::in(self::NOTE_COLORS)],
            'notes.notes.*.grid_column' => ['nullable', 'integer', 'min:0', 'max:200'],
            'notes.notes.*.grid_row' => ['nullable', 'integer', 'min:0', 'max:200'],
            'notes.active_id' => ['required', 'string', 'max:120'],
            'notes.stacked' => ['required', 'boolean'],
            'appearance' => ['nullable', 'array:theme,effects,font_scale,background_mode,background_asset_id,background_uses_light_text'],
            'appearance.theme' => ['required_if:schema_version,2', 'string', Rule::in(['system', 'light', 'dark'])],
            'appearance.effects' => ['required_if:schema_version,2', 'string', Rule::in(['automatic', 'full', 'reduced'])],
            'appearance.font_scale' => ['required_if:schema_version,2', 'string', Rule::in(['small', 'normal', 'large'])],
            'appearance.background_mode' => ['required_if:schema_version,2', 'string', Rule::in(['default', 'custom'])],
            'appearance.background_asset_id' => ['nullable', 'integer', 'min:1'],
            'appearance.background_uses_light_text' => ['required_if:schema_version,2', 'boolean'],
            'profile' => ['nullable', 'array:mode,avatar_asset_id,generated_color,generated_face'],
            'profile.mode' => ['required_if:schema_version,2', 'string', Rule::in(['generated', 'custom'])],
            'profile.avatar_asset_id' => ['nullable', 'integer', 'min:1'],
            'profile.generated_color' => ['required_if:schema_version,2', 'string', 'regex:/\A[0-9a-f]{6}\z/i'],
            'profile.generated_face' => ['required_if:schema_version,2', 'string', Rule::in(['default', 'smile', 'meh', 'frown'])],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $notes = $this->input('notes.notes', []);
            $identifiers = array_column(is_array($notes) ? $notes : [], 'id');

            if (count($identifiers) !== count(array_unique($identifiers))) {
                $validator->errors()->add('notes.notes', 'Cada nota debe tener un identificador único.');
            }

            if (! in_array($this->input('notes.active_id'), $identifiers, true)) {
                $validator->errors()->add('notes.active_id', 'La nota activa debe pertenecer a la colección.');
            }

            if ($this->input('appearance.background_mode') === 'default'
                && $this->input('appearance.background_asset_id') !== null) {
                $validator->errors()->add('appearance.background_asset_id', 'El fondo predeterminado no puede referenciar un archivo.');
            }

            if ($this->input('profile.mode') === 'generated'
                && $this->input('profile.avatar_asset_id') !== null) {
                $validator->errors()->add('profile.avatar_asset_id', 'El avatar generado no puede referenciar un archivo.');
            }

            $this->validateOwnedAsset(
                $validator,
                'appearance.background_asset_id',
                'background',
            );
            $this->validateOwnedAsset(
                $validator,
                'profile.avatar_asset_id',
                'avatar',
            );
        }];
    }

    private function validateOwnedAsset(Validator $validator, string $field, string $purpose): void
    {
        $assetId = $this->input($field);

        if (! is_int($assetId) && ! ctype_digit((string) $assetId)) {
            return;
        }

        $isOwnedActiveAsset = UserConsoleAsset::query()
            ->whereKey((int) $assetId)
            ->where('user_id', $this->user()->id)
            ->where('purpose', $purpose)
            ->whereNull('deleted_at')
            ->exists();

        if (! $isOwnedActiveAsset) {
            $validator->errors()->add($field, 'La imagen seleccionada no está disponible para esta cuenta.');
        }
    }
}
