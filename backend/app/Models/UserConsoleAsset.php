<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Metadata for a private, personal asset used by the central console.
 *
 * No API uses this model yet. Its purpose is to establish the ownership and
 * storage boundary before profile and background upload are introduced.
 */
#[Fillable([
    'purpose',
    'storage_disk',
    'storage_path',
    'content_type',
    'byte_size',
    'sha256',
    'width',
    'height',
    'deleted_at',
])]
class UserConsoleAsset extends Model
{
    protected $table = 'user_console_assets';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'byte_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
