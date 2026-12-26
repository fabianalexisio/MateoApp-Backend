<?php

namespace Database\Factories;

use App\Models\ExternalIdentityLoginAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ExternalIdentityLoginAttempt>
 */
class ExternalIdentityLoginAttemptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => 'google',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'pending',
            'expires_at' => now()->addMinutes(10),
        ];
    }
}
