<?php

namespace App;

use App\Models\ExternalIdentityLoginAttempt;
use App\Models\User;
use App\Models\UserAuthIdentity;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ExternalIdentityLoginService
{
    private const ATTEMPT_EXPIRATION_MINUTES = 10;

    private const STATE_PREFIX = 'login.';

    public function __construct(private CatalogAudit $audit) {}

    public static function isExternalLoginState(?string $state): bool
    {
        return is_string($state) && str_starts_with($state, self::STATE_PREFIX);
    }

    /**
     * Creates an OAuth state that is stored only as an HMAC fingerprint.
     *
     * @return array{attempt: ExternalIdentityLoginAttempt, state: string}
     */
    public function start(string $provider, ?string $ipAddress = null): array
    {
        $this->assertSupportedProvider($provider);

        $state = self::STATE_PREFIX.Str::random(64);
        $attempt = ExternalIdentityLoginAttempt::query()->create([
            'provider' => $provider,
            'state_hash' => $this->fingerprint($state),
            'status' => 'pending',
            'expires_at' => now()->addMinutes(self::ATTEMPT_EXPIRATION_MINUTES),
        ]);

        $this->audit->record(
            'auth.external_login_started',
            null,
            targetType: 'external_identity_login_attempt',
            targetId: $attempt->uuid,
            metadata: ['provider' => $provider],
            ipAddress: $ipAddress,
        );

        return ['attempt' => $attempt, 'state' => $state];
    }

    public function complete(
        string $provider,
        string $state,
        string $issuer,
        string $subject,
        ?string $ipAddress = null,
    ): User {
        $this->assertSupportedProvider($provider);

        if (! self::isExternalLoginState($state)) {
            throw new DomainException('La solicitud de inicio de sesión no es válida.');
        }

        $normalizedIssuer = $this->normalizeIssuer($issuer);
        $normalizedSubject = $this->normalizeSubject($subject);
        $subjectFingerprint = $this->fingerprint($normalizedSubject);
        $failureMessage = null;

        $attempt = DB::transaction(function () use ($provider, $state, $normalizedIssuer, $subjectFingerprint, &$failureMessage): ExternalIdentityLoginAttempt {
            $attempt = ExternalIdentityLoginAttempt::query()
                ->where('provider', $provider)
                ->where('state_hash', $this->fingerprint($state))
                ->lockForUpdate()
                ->first();

            if ($attempt === null || $attempt->status !== 'pending') {
                throw new DomainException('La solicitud de inicio de sesión ya no está disponible.');
            }

            if ($attempt->expires_at->isPast()) {
                $attempt->update(['status' => 'expired']);
                $failureMessage = 'La solicitud de inicio de sesión expiró.';

                return $attempt->refresh();
            }

            $identity = UserAuthIdentity::query()
                ->with('user')
                ->where('provider', $provider)
                ->where('issuer', $normalizedIssuer)
                ->where('subject_fingerprint', $subjectFingerprint)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();

            if ($identity === null || $identity->user === null || $identity->user->status !== 'active') {
                $attempt->update([
                    'status' => 'failed',
                    'failed_at' => now(),
                ]);
                $failureMessage = 'No fue posible iniciar sesión con esta cuenta externa.';

                return $attempt->refresh();
            }

            $now = now();
            $identity->update(['last_used_at' => $now]);
            $attempt->update([
                'status' => 'authenticated',
                'user_id' => $identity->user_id,
                'authenticated_at' => $now,
            ]);

            return $attempt->refresh();
        });

        if ($failureMessage !== null || $attempt->user === null) {
            $this->audit->record(
                'auth.external_login_rejected',
                null,
                targetType: 'external_identity_login_attempt',
                targetId: $attempt->uuid,
                metadata: ['provider' => $provider],
                ipAddress: $ipAddress,
            );

            throw new DomainException($failureMessage ?? 'No fue posible iniciar sesión con esta cuenta externa.');
        }

        $this->audit->record(
            'auth.external_login_succeeded',
            $attempt->user_id,
            targetType: 'external_identity_login_attempt',
            targetId: $attempt->uuid,
            metadata: ['provider' => $provider],
            ipAddress: $ipAddress,
        );

        return $attempt->user;
    }

    public function failByState(string $provider, ?string $state, ?string $ipAddress = null): void
    {
        if (! self::isExternalLoginState($state) || ! in_array($provider, ExternalIdentityLinkService::providers(), true)) {
            return;
        }

        $attempt = DB::transaction(function () use ($provider, $state): ?ExternalIdentityLoginAttempt {
            $attempt = ExternalIdentityLoginAttempt::query()
                ->where('provider', $provider)
                ->where('state_hash', $this->fingerprint($state))
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            if ($attempt === null) {
                return null;
            }

            $attempt->update([
                'status' => 'failed',
                'failed_at' => now(),
            ]);

            return $attempt->refresh();
        });

        if ($attempt !== null) {
            $this->audit->record(
                'auth.external_login_provider_failed',
                null,
                targetType: 'external_identity_login_attempt',
                targetId: $attempt->uuid,
                metadata: ['provider' => $provider],
                ipAddress: $ipAddress,
            );
        }
    }

    private function assertSupportedProvider(string $provider): void
    {
        if (! in_array($provider, ['google', 'microsoft'], true)) {
            throw new DomainException('El proveedor de inicio de sesión no es compatible.');
        }
    }

    private function fingerprint(string $value): string
    {
        $appKey = config('app.key');

        if (! is_string($appKey) || $appKey === '') {
            throw new RuntimeException('No hay una clave de aplicación configurada para proteger la identidad.');
        }

        return hash_hmac('sha256', $value, $appKey);
    }

    private function normalizeIssuer(string $issuer): string
    {
        $normalizedIssuer = trim($issuer);

        if ($normalizedIssuer === '' || mb_strlen($normalizedIssuer) > 255 || filter_var($normalizedIssuer, FILTER_VALIDATE_URL) === false) {
            throw new DomainException('El emisor de identidad no es válido.');
        }

        return $normalizedIssuer;
    }

    private function normalizeSubject(string $subject): string
    {
        $normalizedSubject = trim($subject);

        if ($normalizedSubject === '' || mb_strlen($normalizedSubject) > 2048) {
            throw new DomainException('El identificador de identidad no es válido.');
        }

        return $normalizedSubject;
    }
}
