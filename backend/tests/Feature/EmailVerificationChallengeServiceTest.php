<?php

namespace Tests\Feature;

use App\EmailVerificationChallengeService;
use App\Mail\VerificationCodeMail;
use Illuminate\Support\Facades\Mail;
use Tests\CatalogTestCase;

class EmailVerificationChallengeServiceTest extends CatalogTestCase
{
    public function test_a_code_is_hashed_and_can_be_verified_once(): void
    {
        config()->set('mail.transactional_enabled', true);
        Mail::fake();

        $user = $this->platformAdmin();
        $service = app(EmailVerificationChallengeService::class);
        $challenge = $service->issue($user, 'external_identity_link', 'guardian@example.test', '127.0.0.1');

        $this->assertDatabaseHas('email_verification_challenges', [
            'uuid' => $challenge->uuid,
            'user_id' => $user->id,
            'purpose' => 'external_identity_link',
            'status' => 'pending',
            'delivery_status' => 'accepted',
        ]);
        self::assertNotSame('guardian@example.test', $challenge->getRawOriginal('recipient_email_encrypted'));
        self::assertNotSame('12345678', $challenge->getRawOriginal('code_hash'));

        $code = null;

        Mail::assertSent(VerificationCodeMail::class, function (VerificationCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('guardian@example.test');
        });

        self::assertIsString($code);
        self::assertTrue($service->verify($user, $challenge->uuid, $code, '127.0.0.1'));
        self::assertFalse($service->verify($user, $challenge->uuid, $code, '127.0.0.1'));

        $this->assertDatabaseHas('email_verification_challenges', [
            'uuid' => $challenge->uuid,
            'status' => 'verified',
        ]);
    }

    public function test_an_invalid_code_is_limited_to_five_attempts(): void
    {
        config()->set('mail.transactional_enabled', true);
        Mail::fake();

        $user = $this->platformAdmin();
        $service = app(EmailVerificationChallengeService::class);
        $challenge = $service->issue($user, 'external_identity_link', 'guardian@example.test');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            self::assertFalse($service->verify($user, $challenge->uuid, 'not-a-code'));
        }

        $this->assertDatabaseHas('email_verification_challenges', [
            'uuid' => $challenge->uuid,
            'attempts' => 5,
            'status' => 'cancelled',
        ]);
    }
}
