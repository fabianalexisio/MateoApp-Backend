<?php

namespace App\Http\Requests;

use App\Models\School;
use App\SchoolAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

class UpdateSchoolDashboardPreferencesRequest extends UpdateDashboardPreferencesRequest
{
    public function authorize(): bool
    {
        $school = $this->route('school');
        if (! $school instanceof School || $this->user()?->status !== 'active') {
            return false;
        }
        SchoolAccess::assertMembership($this->user(), $school);

        return true;
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator): void {
            if ($this->input('appearance.background_mode') === 'custom' && $this->input('appearance.background_asset_id') === null) {
                $validator->errors()->add('appearance.background_asset_id', 'Selecciona un fondo para este colegio.');
            }
            if ($this->input('profile.mode') === 'custom' && $this->input('profile.avatar_asset_id') === null) {
                $validator->errors()->add('profile.avatar_asset_id', 'Selecciona una imagen de perfil para este colegio.');
            }
            foreach (['appearance.background_asset_id', 'profile.avatar_asset_id'] as $field) {
                $id = $this->input($field);
                if ($id === null) {
                    continue;
                }
                $owned = DB::table('school_user_assets')->where('school_id', $this->route('school')->id)
                    ->where('user_id', $this->user()->id)->where('user_console_asset_id', $id)->exists();
                if (! $owned) {
                    $validator->errors()->add($field, 'La imagen no está disponible en este colegio.');
                }
            }
        }];
    }
}
