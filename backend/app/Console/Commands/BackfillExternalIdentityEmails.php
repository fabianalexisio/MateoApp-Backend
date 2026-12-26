<?php

namespace App\Console\Commands;

use App\Models\UserAuthIdentity;
use App\Models\UserIdentityLinkAttempt;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

#[Signature('catalog:backfill-external-identity-emails {--dry-run : Cuenta las identidades recuperables sin modificar datos}')]
#[Description('Recupera en forma cifrada el correo confirmado de identidades externas ya vinculadas')]
class BackfillExternalIdentityEmails extends Command
{
    public function handle(): int
    {
        if (! Schema::hasColumn('user_auth_identities', 'email_encrypted')) {
            $this->error('Falta la columna email_encrypted. Ejecute primero las migraciones del Catálogo.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $scanned = 0;
        $recoverable = 0;
        $updated = 0;

        UserAuthIdentity::query()
            ->whereNull('email_encrypted')
            ->orderBy('id')
            ->chunkById(100, function ($identities) use (&$scanned, &$recoverable, &$updated, $dryRun): void {
                foreach ($identities as $identity) {
                    $scanned++;
                    $attempt = UserIdentityLinkAttempt::query()
                        ->with('emailVerificationChallenge')
                        ->where('user_id', $identity->user_id)
                        ->where('provider', $identity->provider)
                        ->where('candidate_issuer', $identity->issuer)
                        ->where('candidate_subject_fingerprint', $identity->subject_fingerprint)
                        ->whereNotNull('confirmed_at')
                        ->whereNotNull('email_verification_challenge_id')
                        ->latest('confirmed_at')
                        ->first();

                    $email = $attempt?->emailVerificationChallenge?->recipient_email_encrypted;

                    if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                        continue;
                    }

                    $recoverable++;

                    if (! $dryRun) {
                        // El cast encryptado del modelo vuelve a cifrar el
                        // valor; no se imprime ni se registra el correo.
                        $identity->update(['email_encrypted' => $email]);
                        $updated++;
                    }
                }
            });

        $verb = $dryRun ? 'recuperables' : 'actualizadas';
        $count = $dryRun ? $recoverable : $updated;
        $this->info("Identidades sin correo: {$scanned}; {$verb}: {$count}.");

        return self::SUCCESS;
    }
}
