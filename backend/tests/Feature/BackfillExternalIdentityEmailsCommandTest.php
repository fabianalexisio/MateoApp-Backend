<?php

namespace Tests\Feature;

use App\Models\EmailVerificationChallenge;
use App\Models\User;
use App\Models\UserAuthIdentity;
use App\Models\UserIdentityLinkAttempt;
use Tests\CatalogTestCase;

class BackfillExternalIdentityEmailsCommandTest extends CatalogTestCase
{
    public function test_it_recovers_only_the_confirmed_owner_email_without_printing_it(): void
    {
        $user = User::factory()->create();
        $subject = 'provider-subject-123';
        $challenge = EmailVerificationChallenge::factory()->for($user)->create([
            'recipient_email_encrypted' => 'owner@example.test',
            'status' => 'verified',
        ]);
        $identity = UserAuthIdentity::factory()->for($user)->create([
            'provider' => 'google',
            'issuer' => 'https://accounts.google.com',
            'subject_encrypted' => $subject,
            'subject_fingerprint' => hash_hmac('sha256', $subject, (string) config('app.key')),
            'email_encrypted' => null,
        ]);
        UserIdentityLinkAttempt::factory()->for($user)->create([
            'provider' => 'google',
            'candidate_issuer' => 'https://accounts.google.com',
            'candidate_subject_encrypted' => $subject,
            'candidate_subject_fingerprint' => $identity->subject_fingerprint,
            'email_verification_challenge_id' => $challenge->id,
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);

        $this->artisan('catalog:backfill-external-identity-emails --dry-run')
            ->expectsOutput('Identidades sin correo: 1; recuperables: 1.')
            ->assertSuccessful();

        self::assertNull($identity->fresh()->email_encrypted);

        $this->artisan('catalog:backfill-external-identity-emails')
            ->expectsOutput('Identidades sin correo: 1; actualizadas: 1.')
            ->assertSuccessful();

        self::assertSame('owner@example.test', $identity->fresh()->email_encrypted);
    }
}
