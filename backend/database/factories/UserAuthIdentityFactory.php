<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserAuthIdentity;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<UserAuthIdentity>
 */
class UserAuthIdentityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $subject = (string) Str::uuid();

        return [
            'user_id' => User::factory(),
            'provider' => 'google',
            'issuer' => 'https://accounts.google.com',
            'subject_encrypted' => $subject,
            'subject_fingerprint' => hash_hmac('sha256', $subject, (string) config('app.key')),
            'email_encrypted' => $this->faker->unique()->safeEmail(),
            'linked_at' => now(),
            'last_used_at' => null,
            'revoked_at' => null,
        ];
    }
}
