<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserIdentityLinkAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<UserIdentityLinkAttempt>
 */
class UserIdentityLinkAttemptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $state = Str::random(64);

        return [
            'user_id' => User::factory(),
            'provider' => 'google',
            'state_hash' => hash_hmac('sha256', $state, (string) config('app.key')),
            'status' => 'pending',
            'candidate_issuer' => null,
            'candidate_subject_encrypted' => null,
            'candidate_subject_fingerprint' => null,
            'email_verification_challenge_id' => null,
            'expires_at' => now()->addMinutes(10),
            'returned_at' => null,
            'confirmed_at' => null,
            'cancelled_at' => null,
            'failed_at' => null,
        ];
    }
}
