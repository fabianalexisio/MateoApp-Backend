<?php

namespace Tests\Feature;

use App\ExternalIdentityLinkService;
use App\Mail\VerificationCodeMail;
use App\Models\UserAuthIdentity;
use Illuminate\Support\Facades\Mail;
use Tests\CatalogTestCase;

class ExternalIdentityLinkServiceTest extends CatalogTestCase
{
    public function test_a_validated_external_identity_requires_email_code_confirmation(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        config()->set('mail.transactional_enabled', true);
        Mail::fake();

        $user = $this->platformAdmin();
        $service = app(ExternalIdentityLinkService::class);

        $linkStart = $service->start($user, 'google', '127.0.0.1');
        $attempt = $linkStart['attempt'];

        self::assertSame('pending', $attempt->status);
        self::assertNotSame($linkStart['state'], $attempt->state_hash);
        self::assertSame(hash_hmac('sha256', $linkStart['state'], (string) config('app.key')), $attempt->state_hash);

        $returnedAttempt = $service->recordValidatedProviderReturn(
            'google',
            $linkStart['state'],
            'https://accounts.google.com',
            'google-subject-123',
            '127.0.0.1',
        );

        self::assertSame('returned', $returnedAttempt->status);
        self::assertSame('google-subject-123', $returnedAttempt->candidate_subject_encrypted);
        self::assertNotSame('google-subject-123', $returnedAttempt->getRawOriginal('candidate_subject_encrypted'));

        $challenge = $service->requestEmailConfirmation(
            $user,
            $returnedAttempt,
            'verified@example.test',
            '127.0.0.1',
        );

        $code = null;

        Mail::assertSent(VerificationCodeMail::class, function (VerificationCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('verified@example.test');
        });

        self::assertIsString($code);
        $identity = $service->confirm($user, $returnedAttempt->refresh(), $code, '127.0.0.1');

        self::assertSame($user->id, $identity->user_id);
        self::assertSame('google', $identity->provider);
        self::assertSame('google-subject-123', $identity->subject_encrypted);
        self::assertSame('verified@example.test', $identity->email_encrypted);
        $this->assertDatabaseHas('user_identity_link_attempts', [
            'id' => $attempt->id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('user_auth_identities', [
            'id' => $identity->id,
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'auth.identity_link_confirmed',
            'target_id' => $identity->uuid,
        ]);
    }

    public function test_a_provider_identity_cannot_be_reassigned_after_it_is_linked(): void
    {
        config()->set('identity_links.providers.google.enabled', true);

        $firstUser = $this->platformAdmin();
        $secondUser = $this->platformAdmin();
        $subject = 'already-linked-google-subject';
        UserAuthIdentity::factory()->for($firstUser)->create([
            'provider' => 'google',
            'issuer' => 'https://accounts.google.com',
            'subject_encrypted' => $subject,
            'subject_fingerprint' => hash_hmac('sha256', $subject, (string) config('app.key')),
        ]);

        $service = app(ExternalIdentityLinkService::class);
        $linkStart = $service->start($secondUser, 'google');

        try {
            $service->recordValidatedProviderReturn(
                'google',
                $linkStart['state'],
                'https://accounts.google.com',
                $subject,
            );
            self::fail('Se esperaba rechazar una identidad ya vinculada.');
        } catch (\DomainException $exception) {
            self::assertSame('Esta cuenta externa ya está vinculada.', $exception->getMessage());
        }

        $this->assertDatabaseHas('user_identity_link_attempts', [
            'id' => $linkStart['attempt']->id,
            'status' => 'failed',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'auth.identity_link_rejected',
            'target_id' => $linkStart['attempt']->uuid,
        ]);
    }

    public function test_a_revoked_identity_can_only_be_reactivated_by_its_original_owner(): void
    {
        config()->set('identity_links.providers.google.enabled', true);
        config()->set('mail.transactional_enabled', true);
        Mail::fake();

        $owner = $this->platformAdmin();
        $otherUser = $this->platformAdmin();
        $subject = 'revoked-google-subject';
        $identity = UserAuthIdentity::factory()->for($owner)->create([
            'provider' => 'google',
            'issuer' => 'https://accounts.google.com',
            'subject_encrypted' => $subject,
            'subject_fingerprint' => hash_hmac('sha256', $subject, (string) config('app.key')),
            'revoked_at' => now(),
        ]);
        $service = app(ExternalIdentityLinkService::class);

        $ownerStart = $service->start($owner, 'google');
        $returnedAttempt = $service->recordValidatedProviderReturn(
            'google',
            $ownerStart['state'],
            'https://accounts.google.com',
            $subject,
        );
        $service->requestEmailConfirmation($owner, $returnedAttempt, 'owner@example.test');
        $code = null;
        Mail::assertSent(VerificationCodeMail::class, function (VerificationCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('owner@example.test');
        });

        $reactivated = $service->confirm($owner, $returnedAttempt->refresh(), (string) $code);
        self::assertSame($identity->id, $reactivated->id);
        self::assertNull($reactivated->revoked_at);

        $service->revoke($owner, $reactivated);
        $otherStart = $service->start($otherUser, 'google');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Esta cuenta externa ya está vinculada.');
        $service->recordValidatedProviderReturn(
            'google',
            $otherStart['state'],
            'https://accounts.google.com',
            $subject,
        );
    }

    public function test_starting_a_new_attempt_cancels_the_previous_open_attempt_for_that_provider(): void
    {
        config()->set('identity_links.providers.google.enabled', true);

        $user = $this->platformAdmin();
        $service = app(ExternalIdentityLinkService::class);
        $firstLinkStart = $service->start($user, 'google');
        $secondLinkStart = $service->start($user, 'google');

        $this->assertDatabaseHas('user_identity_link_attempts', [
            'id' => $firstLinkStart['attempt']->id,
            'status' => 'cancelled',
        ]);
        self::assertSame('pending', $secondLinkStart['attempt']->status);
    }

    public function test_a_failed_provider_callback_closes_only_its_matching_open_attempt(): void
    {
        config()->set('identity_links.providers.google.enabled', true);

        $user = $this->platformAdmin();
        $service = app(ExternalIdentityLinkService::class);
        $firstLinkStart = $service->start($user, 'google', '127.0.0.1');
        $secondLinkStart = $service->start($user, 'google', '127.0.0.1');

        $service->failByState('google', $secondLinkStart['state'], '127.0.0.1', 'attempt_validation');
        $service->failByState('google', 'an-unknown-state', '127.0.0.1');

        $this->assertDatabaseHas('user_identity_link_attempts', [
            'id' => $firstLinkStart['attempt']->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('user_identity_link_attempts', [
            'id' => $secondLinkStart['attempt']->id,
            'status' => 'failed',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'auth.identity_link_provider_failed',
            'target_id' => $secondLinkStart['attempt']->uuid,
            'metadata' => json_encode(['provider' => 'google', 'stage' => 'attempt_validation']),
        ]);
    }
}
