<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserAvatarProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserAvatarProfile>
 */
class UserAvatarProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => 'preset',
            'preset_key' => 'mateo',
            'console_asset_id' => null,
        ];
    }
}
