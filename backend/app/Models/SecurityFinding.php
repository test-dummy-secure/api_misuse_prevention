<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityFinding extends Model
{
    protected $fillable = [
        'assessment_result_id',
        'discovered_api_id',
        'title',
        'severity',
        'classification',
        'confidence',
        'status',
        'description',
        'impact',
        'recommendation',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'decimal:2',
        ];
    }

    public function assessmentResult(): BelongsTo
    {
        return $this->belongsTo(AssessmentResult::class);
    }

    public function discoveredApi(): BelongsTo
    {
        return $this->belongsTo(DiscoveredApi::class);
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(FindingEvidence::class);
    }
}
