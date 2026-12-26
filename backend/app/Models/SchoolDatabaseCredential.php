<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SchoolDatabaseCredential extends Model
{
    /** @var list<string> */
    protected $fillable = ['school_database_id', 'connection_configuration'];

    /** @var list<string> */
    protected $hidden = ['connection_configuration'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'connection_configuration' => 'encrypted:array',
        ];
    }
}
