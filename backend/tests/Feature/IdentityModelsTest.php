<?php

namespace Tests\Feature;

use App\Models\EmailVerificationChallenge;
use App\Models\UserAuthIdentity;
use App\Models\UserIdentityLinkAttempt;
use Tests\CatalogTestCase;

class IdentityModelsTest extends CatalogTestCase
{
    public function test_an_external_identity_is_encrypted_and_belongs_to_its_user(): void
    {
        $user = $this->platformAdmin();
        $identity = UserAuthIdentity::factory()->for($user)->create([
            'subject_encrypted' => 'provider-subject-123',
            'subject_fingerprint' => hash_hmac('sha256', 'provider-subject-123', (string) config('app.key')),
        ]);

        self::assertSame($user->id, $identity->user->id);
        self::assertSame('provider-subject-123', $identity->subject_encrypted);
        self::assertNotSame('provider-subject-123', $identity->getRawOriginal('subject_encrypted'));
        self::assertArrayNotHasKey('subject_encrypted', $identity->toArray());
        self::assertArrayNotHasKey('subject_fingerprint', $identity->toArray());
    }

    public function test_a_link_attempt_keeps_only_hashed_state_and_can_reference_a_challenge(): void
    {
        $user = $this->platformAdmin();
        $challenge = EmailVerificationChallenge::factory()->for($user)->create();
        $attempt = UserIdentityLinkAttempt::factory()->for($user)->create([
            'email_verification_challenge_id' => $challenge->id,
            'candidate_issuer' => 'https://accounts.google.com',
            'candidate_subject_encrypted' => 'provider-subject-456',
            'candidate_subject_fingerprint' => hash_hmac('sha256', 'provider-subject-456', (string) config('app.key')),
        ]);

        self::assertSame($user->id, $attempt->user->id);
        self::assertSame($challenge->id, $attempt->emailVerificationChallenge->id);
        self::assertSame('provider-subject-456', $attempt->candidate_subject_encrypted);
        self::assertNotSame('provider-subject-456', $attempt->getRawOriginal('candidate_subject_encrypted'));
        self::assertArrayNotHasKey('state_hash', $attempt->toArray());
        self::assertArrayNotHasKey('candidate_subject_encrypted', $attempt->toArray());
    }
}
