<?php

namespace App\Models;

use Database\Factories\EmailVerificationChallengeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailVerificationChallenge extends Model
{
    /** @use HasFactory<EmailVerificationChallengeFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'uuid',
        'user_id',
        'purpose',
        'recipient_email_encrypted',
        'recipient_email_fingerprint',
        'code_hash',
        'status',
        'delivery_status',
        'attempts',
        'max_attempts',
        'send_count',
        'last_sent_at',
        'expires_at',
        'verified_at',
        'cancelled_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'recipient_email_encrypted',
        'recipient_email_fingerprint',
        'code_hash',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'recipient_email_encrypted' => 'encrypted',
            'last_sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
