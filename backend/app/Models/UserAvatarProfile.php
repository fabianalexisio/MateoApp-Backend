<?php

namespace App\Models;

use Database\Factories\UserAvatarProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['kind', 'preset_key', 'console_asset_id'])]
class UserAvatarProfile extends Model
{
    /** @use HasFactory<UserAvatarProfileFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<UserConsoleAsset, $this>
     */
    public function consoleAsset(): BelongsTo
    {
        return $this->belongsTo(UserConsoleAsset::class, 'console_asset_id');
    }
}
