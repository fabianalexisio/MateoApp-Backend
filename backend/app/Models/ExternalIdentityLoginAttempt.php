<?php

namespace App\Models;

use Database\Factories\ExternalIdentityLoginAttemptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ExternalIdentityLoginAttempt extends Model
{
    /** @use HasFactory<ExternalIdentityLoginAttemptFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'uuid',
        'provider',
        'state_hash',
        'status',
        'user_id',
        'expires_at',
        'authenticated_at',
        'failed_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'state_hash',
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

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'authenticated_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }
}
