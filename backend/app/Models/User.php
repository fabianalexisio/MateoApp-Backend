<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'username', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            $user->uuid ??= (string) Str::uuid();
        });
    }

    public function hasPlatformRole(string $role): bool
    {
        return DB::table('platform_role_assignments')
            ->where('user_id', $this->getKey())
            ->where('role_key', $role)
            ->exists();
    }

    public function emailVerificationChallenges(): HasMany
    {
        return $this->hasMany(EmailVerificationChallenge::class);
    }

    public function authIdentities(): HasMany
    {
        return $this->hasMany(UserAuthIdentity::class);
    }

    public function identityLinkAttempts(): HasMany
    {
        return $this->hasMany(UserIdentityLinkAttempt::class);
    }

    /**
     * @return HasOne<UserAvatarProfile, $this>
     */
    public function avatarProfile(): HasOne
    {
        return $this->hasOne(UserAvatarProfile::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'status' => 'string',
            'password' => 'hashed',
        ];
    }
}
