<?php

namespace Database\Factories;

use App\Models\EmailVerificationChallenge;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<EmailVerificationChallenge>
 */
class EmailVerificationChallengeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $email = fake()->safeEmail();

        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'purpose' => 'external_identity_link',
            'recipient_email_encrypted' => $email,
            'recipient_email_fingerprint' => hash_hmac('sha256', $email, (string) config('app.key')),
            'code_hash' => Hash::make('12345678'),
            'status' => 'pending',
            'delivery_status' => 'accepted',
            'attempts' => 0,
            'max_attempts' => 5,
            'send_count' => 1,
            'last_sent_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'verified_at' => null,
            'cancelled_at' => null,
        ];
    }
}
