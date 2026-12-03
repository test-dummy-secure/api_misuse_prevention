<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityTestDefinition extends Model
{
    protected $fillable = [
        'key',
        'name',
        'category',
        'description',
        'owasp_refs',
        'applicability',
        'severity_default',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'owasp_refs' => 'array',
            'applicability' => 'array',
            'active' => 'boolean',
        ];
    }

    public function results(): HasMany
    {
        return $this->hasMany(AssessmentResult::class);
    }
}
