<?php

namespace App\Models;

use Database\Factories\SchoolInstitutionalProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SchoolInstitutionalProfile extends Model
{
    /** @use HasFactory<SchoolInstitutionalProfileFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'dependency',
        'maintainer_name',
        'maintainer_type',
        'maintainer_rut',
        'region_code',
        'commune',
        'address_line',
        'address_number',
        'address_complement',
        'phone',
        'contact_email',
        'website_url',
    ];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
