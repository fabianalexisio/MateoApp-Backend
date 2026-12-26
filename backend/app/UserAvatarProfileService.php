<?php

namespace App;

use App\Models\User;
use App\Models\UserAvatarProfile;
use App\Models\UserConsoleAsset;
use App\Models\UserDashboardPreference;
use DomainException;
use Illuminate\Support\Facades\DB;

class UserAvatarProfileService
{
    public const DEFAULT_PRESET_KEY = 'mateo';

    /** @var list<string> */
    private const PRESET_KEYS = [self::DEFAULT_PRESET_KEY];

    /**
     * Creates the central profile lazily. This also preserves a previously
     * uploaded avatar that was stored in the former dashboard preference.
     */
    public function profileFor(User $user): UserAvatarProfile
    {
        return DB::transaction(function () use ($user): UserAvatarProfile {
            $profile = UserAvatarProfile::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($profile instanceof UserAvatarProfile) {
                return $this->normalize($profile, $user);
            }

            $legacyPreference = UserDashboardPreference::query()
                ->where('user_id', $user->id)
                ->first();
            $legacyProfile = $legacyPreference?->preferences;
            $legacyAvatarAssetId = is_array($legacyProfile)
                ? data_get($legacyProfile, 'profile.avatar_asset_id')
                : null;

            $asset = $this->ownedAvatarAsset($user, $legacyAvatarAssetId);
            $profile = new UserAvatarProfile;
            $profile->user_id = $user->id;
            $profile->kind = $asset instanceof UserConsoleAsset ? 'uploaded' : 'preset';
            $profile->preset_key = $asset instanceof UserConsoleAsset ? null : self::DEFAULT_PRESET_KEY;
            $profile->console_asset_id = $asset?->id;
            $profile->save();

            return $profile;
        });
    }

    /**
     * @param  array{kind: string, preset_key?: string|null, console_asset_id?: int|null}  $attributes
     */
    public function update(User $user, array $attributes, ?string $ipAddress): UserAvatarProfile
    {
        return DB::transaction(function () use ($user, $attributes, $ipAddress): UserAvatarProfile {
            $profile = $this->profileFor($user);
            $kind = $attributes['kind'];

            if ($kind === 'preset') {
                $presetKey = $attributes['preset_key'] ?? self::DEFAULT_PRESET_KEY;

                if (! in_array($presetKey, self::PRESET_KEYS, true)) {
                    throw new DomainException('El avatar seleccionado no está disponible.');
                }

                $profile->kind = 'preset';
                $profile->preset_key = $presetKey;
                $profile->console_asset_id = null;
            } else {
                $asset = $this->ownedAvatarAsset($user, $attributes['console_asset_id'] ?? null);

                if (! $asset instanceof UserConsoleAsset) {
                    throw new DomainException('La imagen seleccionada no está disponible para esta cuenta.');
                }

                $profile->kind = 'uploaded';
                $profile->preset_key = null;
                $profile->console_asset_id = $asset->id;
            }

            $profile->save();

            app(CatalogAudit::class)->record(
                'user.avatar_profile_changed',
                $user->id,
                targetType: 'user_avatar_profile',
                targetId: (string) $profile->id,
                metadata: ['kind' => $profile->kind, 'preset_key' => $profile->preset_key],
                ipAddress: $ipAddress,
            );

            return $profile;
        });
    }

    /**
     * @return array{kind: string, preset_key: string|null, console_asset_id: int|null, presets: list<string>}
     */
    public function payload(UserAvatarProfile $profile): array
    {
        return [
            'kind' => $profile->kind,
            'preset_key' => $profile->preset_key,
            'console_asset_id' => $profile->console_asset_id,
            'presets' => self::PRESET_KEYS,
        ];
    }

    private function normalize(UserAvatarProfile $profile, User $user): UserAvatarProfile
    {
        if ($profile->kind === 'uploaded' && ! ($this->ownedAvatarAsset($user, $profile->console_asset_id) instanceof UserConsoleAsset)) {
            $profile->kind = 'preset';
            $profile->preset_key = self::DEFAULT_PRESET_KEY;
            $profile->console_asset_id = null;
            $profile->save();
        }

        if ($profile->kind !== 'uploaded' && ! in_array($profile->preset_key, self::PRESET_KEYS, true)) {
            $profile->kind = 'preset';
            $profile->preset_key = self::DEFAULT_PRESET_KEY;
            $profile->console_asset_id = null;
            $profile->save();
        }

        return $profile;
    }

    private function ownedAvatarAsset(User $user, mixed $assetId): ?UserConsoleAsset
    {
        if (! is_int($assetId) && ! ctype_digit((string) $assetId)) {
            return null;
        }

        return UserConsoleAsset::query()
            ->whereKey((int) $assetId)
            ->where('user_id', $user->id)
            ->where('purpose', 'avatar')
            ->whereNull('deleted_at')
            ->first();
    }
}
