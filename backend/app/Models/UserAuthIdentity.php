<?php

namespace App\Models;

use Database\Factories\UserAuthIdentityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class UserAuthIdentity extends Model
{
    /** @use HasFactory<UserAuthIdentityFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'uuid',
        'user_id',
        'provider',
        'issuer',
        'subject_encrypted',
        'subject_fingerprint',
        'email_encrypted',
        'linked_at',
        'last_used_at',
        'revoked_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'subject_encrypted',
        'subject_fingerprint',
        'email_encrypted',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $identity): void {
            $identity->uuid ??= (string) Str::uuid();
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
            'subject_encrypted' => 'encrypted',
            // El correo se conserva cifrado para que la persona propietaria
            // pueda reconocer la cuenta vinculada. No identifica ni autoriza;
            // su consulta administrativa escolar se limita a la decisión 0053.
            'email_encrypted' => 'encrypted',
            'linked_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
