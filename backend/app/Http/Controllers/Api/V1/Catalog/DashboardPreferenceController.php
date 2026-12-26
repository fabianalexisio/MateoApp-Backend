<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateDashboardPreferencesRequest;
use App\Models\UserDashboardPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardPreferenceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $preference = UserDashboardPreference::query()
            ->where('user_id', $request->user()->id)
            ->first();

        return response()->json(['data' => $this->payload($preference)]);
    }

    public function update(UpdateDashboardPreferencesRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $preference = UserDashboardPreference::query()
            ->firstOrNew(['user_id' => $request->user()->id]);

        // The user id is derived solely from the authenticated session. It is
        // intentionally not a fillable or client-provided preference field.
        $preference->user_id = $request->user()->id;
        $existing = is_array($preference->preferences) ? $preference->preferences : [];
        $preference->fill([
            'schema_version' => 2,
            'preferences' => $this->normalizePreferences($validated, $existing),
        ]);
        $preference->save();

        return response()->json(['data' => $this->payload($preference)]);
    }

    /**
     * @return array{schema_version: int, widgets: array<string, mixed>, notes: array<string, mixed>, appearance: array<string, mixed>, profile: array<string, mixed>}
     */
    private function payload(?UserDashboardPreference $preference): array
    {
        $preferences = $preference?->preferences;

        return [
            'schema_version' => 2,
            ...$this->normalizePreferences([], is_array($preferences) ? $preferences : []),
        ];
    }

    /**
     * Keeps v1 widget/note data intact while supplying v2 console defaults.
     *
     * @param  array<string, mixed>  $incoming
     * @param  array<string, mixed>  $existing
     * @return array{widgets: array<string, mixed>, notes: array<string, mixed>, appearance: array<string, mixed>, profile: array<string, mixed>}
     */
    protected function normalizePreferences(array $incoming, array $existing): array
    {
        $defaults = [
            'widgets' => [
                'enabled' => ['analog_clock'],
                'placements' => [],
            ],
            'notes' => [
                'notes' => [[
                    'id' => 'note-default',
                    'content' => '',
                    'color' => 'yellow',
                    'grid_column' => null,
                    'grid_row' => null,
                ]],
                'active_id' => 'note-default',
                'stacked' => false,
            ],
            'appearance' => [
                'theme' => 'system',
                'effects' => 'automatic',
                'font_scale' => 'normal',
                'background_mode' => 'default',
                'background_asset_id' => null,
                'background_uses_light_text' => false,
            ],
            'profile' => [
                'mode' => 'generated',
                'avatar_asset_id' => null,
                'generated_color' => '2f91ff',
                'generated_face' => 'default',
            ],
        ];

        return [
            'widgets' => $incoming['widgets'] ?? $existing['widgets'] ?? $defaults['widgets'],
            'notes' => $incoming['notes'] ?? $existing['notes'] ?? $defaults['notes'],
            'appearance' => array_replace(
                $defaults['appearance'],
                is_array($existing['appearance'] ?? null) ? $existing['appearance'] : [],
                is_array($incoming['appearance'] ?? null) ? $incoming['appearance'] : [],
            ),
            'profile' => array_replace(
                $defaults['profile'],
                is_array($existing['profile'] ?? null) ? $existing['profile'] : [],
                is_array($incoming['profile'] ?? null) ? $incoming['profile'] : [],
            ),
        ];
    }
}
