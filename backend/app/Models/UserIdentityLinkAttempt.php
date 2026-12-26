<?php

namespace App\Models;

use Database\Factories\UserIdentityLinkAttemptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class UserIdentityLinkAttempt extends Model
{
    /** @use HasFactory<UserIdentityLinkAttemptFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'uuid',
        'user_id',
        'provider',
        'state_hash',
        'status',
        'candidate_issuer',
        'candidate_subject_encrypted',
        'candidate_subject_fingerprint',
        'email_verification_challenge_id',
        'expires_at',
        'returned_at',
        'confirmed_at',
        'cancelled_at',
        'failed_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'state_hash',
        'candidate_subject_encrypted',
        'candidate_subject_fingerprint',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $attempt): void {
            $attempt->uuid ??= (string) Str::uuid();
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function emailVerificationChallenge(): BelongsTo
    {
        return $this->belongsTo(EmailVerificationChallenge::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'candidate_subject_encrypted' => 'encrypted',
            'expires_at' => 'datetime',
            'returned_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }
}
