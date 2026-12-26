<?php

namespace App;

use App\Mail\VerificationCodeMail;
use App\Models\EmailVerificationChallenge;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class EmailVerificationChallengeService
{
    private const CODE_LENGTH = 8;

    private const EXPIRATION_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    private const RESEND_COOLDOWN_SECONDS = 60;

    private const MAX_SENDS_PER_HOUR = 3;

    public function __construct(private CatalogAudit $audit) {}

    public function issue(User $user, string $purpose, string $recipientEmail, ?string $ipAddress = null): EmailVerificationChallenge
    {
        $this->assertTransactionalMailIsEnabled();

        $normalizedEmail = $this->normalizeEmail($recipientEmail);
        $now = now();
        $code = $this->generateCode();
        $fingerprint = $this->fingerprint($normalizedEmail);

        $challenge = DB::transaction(function () use ($user, $purpose, $normalizedEmail, $fingerprint, $now, $code): EmailVerificationChallenge {
            $latestChallenge = EmailVerificationChallenge::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->latest('created_at')
                ->lockForUpdate()
                ->first();

            if ($latestChallenge !== null && $latestChallenge->last_sent_at?->greaterThan($now->copy()->subSeconds(self::RESEND_COOLDOWN_SECONDS))) {
                throw new DomainException('Espera un momento antes de solicitar otro código.');
            }

            $recentCount = EmailVerificationChallenge::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->where('created_at', '>=', $now->copy()->subHour())
                ->count();

            if ($recentCount >= self::MAX_SENDS_PER_HOUR) {
                throw new DomainException('Se alcanzó el límite de solicitudes de código. Intenta más tarde.');
            }

            EmailVerificationChallenge::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->where('status', 'pending')
                ->update([
                    'status' => 'cancelled',
                    'cancelled_at' => $now,
                    'updated_at' => $now,
                ]);

            return EmailVerificationChallenge::query()->create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->id,
                'purpose' => $purpose,
                'recipient_email_encrypted' => $normalizedEmail,
                'recipient_email_fingerprint' => $fingerprint,
                'code_hash' => Hash::make($code),
                'status' => 'pending',
                'delivery_status' => 'pending',
                'attempts' => 0,
                'max_attempts' => self::MAX_ATTEMPTS,
                'send_count' => 1,
                'last_sent_at' => $now,
                'expires_at' => $now->copy()->addMinutes(self::EXPIRATION_MINUTES),
            ]);
        });

        try {
            Mail::to($normalizedEmail)->send(new VerificationCodeMail($code, self::EXPIRATION_MINUTES));
        } catch (Throwable) {
            $challenge->update([
                'status' => 'cancelled',
                'delivery_status' => 'failed',
                'cancelled_at' => now(),
            ]);

            $this->audit->record(
                'auth.verification_code_delivery_failed',
                $user->id,
                targetType: 'email_verification_challenge',
                targetId: $challenge->uuid,
                metadata: ['purpose' => $purpose],
                ipAddress: $ipAddress,
            );

            throw new RuntimeException('No fue posible enviar el código de verificación.');
        }

        $challenge->update(['delivery_status' => 'accepted']);

        $this->audit->record(
            'auth.verification_code_requested',
            $user->id,
            targetType: 'email_verification_challenge',
            targetId: $challenge->uuid,
            metadata: ['purpose' => $purpose],
            ipAddress: $ipAddress,
        );

        return $challenge->refresh();
    }

    public function verify(User $user, string $challengeUuid, string $code, ?string $ipAddress = null): bool
    {
        return DB::transaction(function () use ($user, $challengeUuid, $code, $ipAddress): bool {
            $challenge = EmailVerificationChallenge::query()
                ->where('uuid', $challengeUuid)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($challenge === null || $challenge->status !== 'pending' || $challenge->delivery_status !== 'accepted') {
                return false;
            }

            if ($challenge->expires_at->isPast()) {
                $challenge->update(['status' => 'expired']);

                return false;
            }

            if (! Hash::check($code, $challenge->code_hash)) {
                $attempts = $challenge->attempts + 1;
                $challenge->update([
                    'attempts' => $attempts,
                    'status' => $attempts >= $challenge->max_attempts ? 'cancelled' : 'pending',
                    'cancelled_at' => $attempts >= $challenge->max_attempts ? now() : null,
                ]);

                $this->audit->record(
                    'auth.verification_code_rejected',
                    $user->id,
                    targetType: 'email_verification_challenge',
                    targetId: $challenge->uuid,
                    ipAddress: $ipAddress,
                );

                return false;
            }

            $challenge->update([
                'status' => 'verified',
                'verified_at' => now(),
            ]);

            $this->audit->record(
                'auth.verification_code_verified',
                $user->id,
                targetType: 'email_verification_challenge',
                targetId: $challenge->uuid,
                ipAddress: $ipAddress,
            );

            return true;
        });
    }

    private function assertTransactionalMailIsEnabled(): void
    {
        if (! config('mail.transactional_enabled')) {
            throw new RuntimeException('El correo transaccional aún no está habilitado.');
        }
    }

    private function generateCode(): string
    {
        return str_pad((string) random_int(0, (10 ** self::CODE_LENGTH) - 1), self::CODE_LENGTH, '0', STR_PAD_LEFT);
    }

    private function normalizeEmail(string $recipientEmail): string
    {
        $normalizedEmail = Str::lower(trim($recipientEmail));

        if (filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('La dirección de correo no es válida.');
        }

        return $normalizedEmail;
    }

    private function fingerprint(string $normalizedEmail): string
    {
        $appKey = config('app.key');

        if (! is_string($appKey) || $appKey === '') {
            throw new RuntimeException('No hay una clave de aplicación configurada para proteger el correo.');
        }

        return hash_hmac('sha256', $normalizedEmail, $appKey);
    }
}
