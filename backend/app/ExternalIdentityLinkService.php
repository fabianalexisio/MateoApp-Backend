<?php

namespace App;

use App\Models\EmailVerificationChallenge;
use App\Models\User;
use App\Models\UserAuthIdentity;
use App\Models\UserIdentityLinkAttempt;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ExternalIdentityLinkService
{
    /** @var list<string> */
    private const PROVIDERS = ['google', 'microsoft', 'apple'];

    private const ATTEMPT_EXPIRATION_MINUTES = 10;

    private const EMAIL_CHALLENGE_PURPOSE = 'external_identity_link';

    public function __construct(
        private CatalogAudit $audit,
        private EmailVerificationChallengeService $emailVerificationChallenges,
    ) {}

    /**
     * @return list<string>
     */
    public static function providers(): array
    {
        return self::PROVIDERS;
    }

    public function providerIsEnabled(string $provider): bool
    {
        $this->assertKnownProvider($provider);

        return config("identity_links.providers.{$provider}.enabled") === true;
    }

    /**
     * @return list<string>
     */
    public function enabledProviderKeys(): array
    {
        return array_values(array_filter(
            self::providers(),
            fn (string $provider): bool => $this->providerIsEnabled($provider),
        ));
    }

    /**
     * Begins a server-owned OAuth/OpenID Connect state exchange.
     *
     * The state is intentionally returned only to the future provider adapter;
     * it must never be sent back in an API response or written to audit data.
     *
     * @return array{attempt: UserIdentityLinkAttempt, state: string}
     */
    public function start(User $user, string $provider, ?string $ipAddress = null, ?int $actorUserId = null, ?int $schoolId = null): array
    {
        $this->assertKnownProvider($provider);

        if (! $this->providerIsEnabled($provider)) {
            throw new DomainException('Este proveedor todavía no está habilitado.');
        }

        $now = now();
        $state = Str::random(64);
        $stateHash = $this->fingerprint($state);

        $attempt = DB::transaction(function () use ($user, $provider, $now, $stateHash): UserIdentityLinkAttempt {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $activeAttempts = UserIdentityLinkAttempt::query()
                ->where('user_id', $user->id)
                ->where('provider', $provider)
                ->whereIn('status', ['pending', 'returned'])
                ->lockForUpdate()
                ->get();

            foreach ($activeAttempts as $activeAttempt) {
                $activeAttempt->update([
                    'status' => 'cancelled',
                    'cancelled_at' => $now,
                ]);
            }

            $challengeIds = $activeAttempts
                ->pluck('email_verification_challenge_id')
                ->filter()
                ->all();

            if ($challengeIds !== []) {
                EmailVerificationChallenge::query()
                    ->whereIn('id', $challengeIds)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'cancelled',
                        'cancelled_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            return UserIdentityLinkAttempt::query()->create([
                'user_id' => $user->id,
                'provider' => $provider,
                'state_hash' => $stateHash,
                'status' => 'pending',
                'expires_at' => $now->copy()->addMinutes(self::ATTEMPT_EXPIRATION_MINUTES),
            ]);
        });

        $this->audit->record(
            'auth.identity_link_started',
            $actorUserId ?? $user->id,
            $schoolId,
            targetType: 'user_identity_link_attempt',
            targetId: $attempt->uuid,
            metadata: ['provider' => $provider],
            ipAddress: $ipAddress,
        );

        return ['attempt' => $attempt, 'state' => $state];
    }

    public function cancel(User $user, UserIdentityLinkAttempt $identityLinkAttempt, ?string $ipAddress = null, ?int $actorUserId = null, ?int $schoolId = null): UserIdentityLinkAttempt
    {
        $attempt = DB::transaction(function () use ($user, $identityLinkAttempt): UserIdentityLinkAttempt {
            $attempt = UserIdentityLinkAttempt::query()
                ->whereKey($identityLinkAttempt->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($attempt === null) {
                throw new DomainException('El intento de vinculación no está disponible.');
            }

            if (! in_array($attempt->status, ['pending', 'returned'], true)) {
                throw new DomainException('El intento de vinculación ya no se puede cancelar.');
            }

            $attempt->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
            ]);

            if ($attempt->email_verification_challenge_id !== null) {
                EmailVerificationChallenge::query()
                    ->whereKey($attempt->email_verification_challenge_id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'cancelled',
                        'cancelled_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            return $attempt->refresh();
        });

        $this->audit->record(
            'auth.identity_link_cancelled',
            $actorUserId ?? $user->id,
            $schoolId,
            targetType: 'user_identity_link_attempt',
            targetId: $attempt->uuid,
            metadata: ['provider' => $attempt->provider],
            ipAddress: $ipAddress,
        );

        return $attempt;
    }

    /**
     * Safely closes an uncompleted attempt when a provider callback is denied,
     * expired, or fails its cryptographic validation. The raw state is never
     * recorded; it is only transformed to the same keyed fingerprint used at
     * creation time.
     */
    public function failByState(
        string $provider,
        ?string $state,
        ?string $ipAddress = null,
        string $failureStage = 'provider_exchange',
    ): void {
        if (! in_array($provider, self::PROVIDERS, true) || ! is_string($state) || $state === '') {
            return;
        }

        $attempt = DB::transaction(function () use ($provider, $state): ?UserIdentityLinkAttempt {
            $attempt = UserIdentityLinkAttempt::query()
                ->where('provider', $provider)
                ->where('state_hash', $this->fingerprint($state))
                ->whereIn('status', ['pending', 'returned'])
                ->lockForUpdate()
                ->first();

            if ($attempt === null) {
                return null;
            }

            $attempt->update([
                'status' => 'failed',
                'failed_at' => now(),
            ]);

            if ($attempt->email_verification_challenge_id !== null) {
                EmailVerificationChallenge::query()
                    ->whereKey($attempt->email_verification_challenge_id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'cancelled',
                        'cancelled_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            return $attempt->refresh();
        });

        if ($attempt !== null) {
            $this->audit->record(
                'auth.identity_link_provider_failed',
                $attempt->user_id,
                targetType: 'user_identity_link_attempt',
                targetId: $attempt->uuid,
                metadata: [
                    'provider' => $provider,
                    'stage' => $this->safeFailureStage($failureStage),
                ],
                ipAddress: $ipAddress,
            );
        }
    }

    /**
     * Records an identity only after a provider adapter has independently
     * verified its OAuth/OpenID Connect response.
     */
    public function recordValidatedProviderReturn(
        string $provider,
        string $state,
        string $issuer,
        string $subject,
        ?string $ipAddress = null,
    ): UserIdentityLinkAttempt {
        $this->assertKnownProvider($provider);
        $normalizedIssuer = $this->normalizeIssuer($issuer);
        $normalizedSubject = $this->normalizeSubject($subject);
        $stateHash = $this->fingerprint($state);
        $subjectFingerprint = $this->fingerprint($normalizedSubject);

        $failureMessage = null;

        $attempt = DB::transaction(function () use ($provider, $stateHash, $normalizedIssuer, $normalizedSubject, $subjectFingerprint, &$failureMessage): UserIdentityLinkAttempt {
            $attempt = UserIdentityLinkAttempt::query()
                ->where('provider', $provider)
                ->where('state_hash', $stateHash)
                ->lockForUpdate()
                ->first();

            if ($attempt === null) {
                throw new DomainException('La vinculación no es válida o ya expiró.');
            }

            if ($attempt->status !== 'pending') {
                throw new DomainException('La vinculación ya no está disponible.');
            }

            if ($attempt->expires_at->isPast()) {
                $attempt->update(['status' => 'expired']);
                $failureMessage = 'La vinculación expiró. Inicia una nueva solicitud.';

                return $attempt->refresh();
            }

            $existingIdentity = UserAuthIdentity::query()
                ->where('provider', $provider)
                ->where('issuer', $normalizedIssuer)
                ->where('subject_fingerprint', $subjectFingerprint)
                ->first();

            // Una identidad revocada puede volver a ser confirmada solamente
            // por su propietario original. Así no enviamos desafíos inútiles
            // a otra cuenta ni dejamos abierta una eventual transferencia.
            if ($existingIdentity !== null && (
                $existingIdentity->revoked_at === null
                || $existingIdentity->user_id !== $attempt->user_id
            )) {
                $attempt->update([
                    'status' => 'failed',
                    'failed_at' => now(),
                ]);
                $failureMessage = 'Esta cuenta externa ya está vinculada.';

                return $attempt->refresh();
            }

            $attempt->update([
                'status' => 'returned',
                'candidate_issuer' => $normalizedIssuer,
                'candidate_subject_encrypted' => $normalizedSubject,
                'candidate_subject_fingerprint' => $subjectFingerprint,
                'returned_at' => now(),
            ]);

            return $attempt->refresh();
        });

        if ($failureMessage !== null) {
            $this->audit->record(
                'auth.identity_link_rejected',
                $attempt->user_id,
                targetType: 'user_identity_link_attempt',
                targetId: $attempt->uuid,
                metadata: ['provider' => $provider],
                ipAddress: $ipAddress,
            );

            throw new DomainException($failureMessage);
        }

        $this->audit->record(
            'auth.identity_link_provider_returned',
            $attempt->user_id,
            targetType: 'user_identity_link_attempt',
            targetId: $attempt->uuid,
            metadata: ['provider' => $provider],
            ipAddress: $ipAddress,
        );

        return $attempt;
    }

    /**
     * Sends the owner-confirmation code to the email claim verified by the
     * provider adapter. It does not trust an email received from the browser.
     */
    public function requestEmailConfirmation(
        User $user,
        UserIdentityLinkAttempt $identityLinkAttempt,
        string $providerVerifiedEmail,
        ?string $ipAddress = null,
    ): EmailVerificationChallenge {
        $this->assertAttemptCanBeConfirmed($user, $identityLinkAttempt);

        $challenge = $this->emailVerificationChallenges->issue(
            $user,
            self::EMAIL_CHALLENGE_PURPOSE,
            $providerVerifiedEmail,
            $ipAddress,
        );

        DB::transaction(function () use ($user, $identityLinkAttempt, $challenge): void {
            $attempt = UserIdentityLinkAttempt::query()
                ->whereKey($identityLinkAttempt->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($attempt === null || $attempt->status !== 'returned' || $attempt->expires_at->isPast()) {
                throw new DomainException('La vinculación ya no está disponible.');
            }

            $attempt->update(['email_verification_challenge_id' => $challenge->id]);
        });

        return $challenge;
    }

    public function confirm(
        User $user,
        UserIdentityLinkAttempt $identityLinkAttempt,
        string $code,
        ?string $ipAddress = null,
        ?int $actorUserId = null,
        ?int $schoolId = null,
    ): UserAuthIdentity {
        $this->assertAttemptCanBeConfirmed($user, $identityLinkAttempt);
        $challenge = $identityLinkAttempt->emailVerificationChallenge;

        if ($challenge === null || ! $this->emailVerificationChallenges->verify($user, $challenge->uuid, $code, $ipAddress)) {
            throw new DomainException('El código de confirmación no es válido.');
        }

        $failureMessage = null;

        $identity = DB::transaction(function () use ($user, $identityLinkAttempt, $challenge, &$failureMessage): ?UserAuthIdentity {
            $attempt = UserIdentityLinkAttempt::query()
                ->whereKey($identityLinkAttempt->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (
                $attempt === null
                || $attempt->status !== 'returned'
                || $attempt->expires_at->isPast()
                || $attempt->email_verification_challenge_id !== $challenge->id
                || $attempt->candidate_issuer === null
                || $attempt->candidate_subject_encrypted === null
                || $attempt->candidate_subject_fingerprint === null
            ) {
                throw new DomainException('La vinculación ya no está disponible.');
            }

            $verifiedChallenge = EmailVerificationChallenge::query()
                ->whereKey($challenge->id)
                ->lockForUpdate()
                ->first();

            if ($verifiedChallenge?->status !== 'verified') {
                throw new DomainException('El código de confirmación no es válido.');
            }

            $existingIdentity = UserAuthIdentity::query()
                ->where('provider', $attempt->provider)
                ->where('issuer', $attempt->candidate_issuer)
                ->where('subject_fingerprint', $attempt->candidate_subject_fingerprint)
                ->lockForUpdate()
                ->first();

            if ($existingIdentity !== null && ($existingIdentity->revoked_at === null || $existingIdentity->user_id !== $user->id)) {
                $attempt->update([
                    'status' => 'failed',
                    'failed_at' => now(),
                ]);
                $failureMessage = 'Esta cuenta externa ya está vinculada.';

                return null;
            }

            $identity = $existingIdentity ?? UserAuthIdentity::query()->create([
                'user_id' => $user->id,
                'provider' => $attempt->provider,
                'issuer' => $attempt->candidate_issuer,
                'subject_encrypted' => $attempt->candidate_subject_encrypted,
                'subject_fingerprint' => $attempt->candidate_subject_fingerprint,
                // Es el correo validado por el proveedor y confirmado por
                // código. Laravel lo cifra mediante el cast del modelo.
                'email_encrypted' => $verifiedChallenge->recipient_email_encrypted,
                'linked_at' => now(),
            ]);

            if ($existingIdentity !== null) {
                $identity->update([
                    'revoked_at' => null,
                    'linked_at' => now(),
                    'last_used_at' => null,
                    'email_encrypted' => $verifiedChallenge->recipient_email_encrypted,
                ]);
            }

            $attempt->update([
                'status' => 'confirmed',
                'confirmed_at' => now(),
            ]);

            return $identity;
        });

        if ($failureMessage !== null || $identity === null) {
            if ($failureMessage !== null) {
                $this->audit->record(
                    'auth.identity_link_rejected',
                    $actorUserId ?? $user->id,
                    $schoolId,
                    targetType: 'user_identity_link_attempt',
                    targetId: $identityLinkAttempt->uuid,
                    metadata: ['provider' => $identityLinkAttempt->provider],
                    ipAddress: $ipAddress,
                );
            }

            throw new DomainException($failureMessage ?? 'La vinculación ya no está disponible.');
        }

        $this->audit->record(
            'auth.identity_link_confirmed',
            $actorUserId ?? $user->id,
            $schoolId,
            targetType: 'user_auth_identity',
            targetId: $identity->uuid,
            metadata: ['provider' => $identity->provider],
            ipAddress: $ipAddress,
        );

        return $identity;
    }

    /**
     * Preserves the identity row for traceability and prevents an unlinked
     * provider subject from silently being attached to another user later.
     */
    public function revoke(
        User $user,
        UserAuthIdentity $userAuthIdentity,
        ?string $ipAddress = null,
    ): UserAuthIdentity {
        $identity = DB::transaction(function () use ($user, $userAuthIdentity): UserAuthIdentity {
            $identity = UserAuthIdentity::query()
                ->whereKey($userAuthIdentity->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($identity === null) {
                throw new DomainException('La cuenta vinculada no está disponible.');
            }

            if ($identity->revoked_at !== null) {
                throw new DomainException('La cuenta vinculada ya fue desvinculada.');
            }

            $identity->update(['revoked_at' => now()]);

            return $identity->refresh();
        });

        $this->audit->record(
            'auth.identity_link_revoked',
            $user->id,
            targetType: 'user_auth_identity',
            targetId: $identity->uuid,
            metadata: ['provider' => $identity->provider],
            ipAddress: $ipAddress,
        );

        return $identity;
    }

    private function assertAttemptCanBeConfirmed(User $user, UserIdentityLinkAttempt $identityLinkAttempt): void
    {
        if (
            $identityLinkAttempt->user_id !== $user->id
            || $identityLinkAttempt->status !== 'returned'
            || $identityLinkAttempt->expires_at->isPast()
        ) {
            throw new DomainException('La vinculación ya no está disponible.');
        }
    }

    private function assertKnownProvider(string $provider): void
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new DomainException('El proveedor de identidad no es compatible.');
        }
    }

    private function safeFailureStage(string $failureStage): string
    {
        return in_array($failureStage, ['provider_exchange', 'attempt_validation', 'email_challenge'], true)
            ? $failureStage
            : 'provider_exchange';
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

        if (
            $normalizedIssuer === ''
            || mb_strlen($normalizedIssuer) > 255
            || filter_var($normalizedIssuer, FILTER_VALIDATE_URL) === false
        ) {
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
