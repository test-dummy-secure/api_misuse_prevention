<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssessmentApiItem extends Model
{
    protected $fillable = [
        'assessment_run_id',
        'discovered_api_id',
        'status',
    ];

    public function assessmentRun(): BelongsTo
    {
        return $this->belongsTo(AssessmentRun::class);
    }

    public function discoveredApi(): BelongsTo
    {
        return $this->belongsTo(DiscoveredApi::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(AssessmentResult::class);
    }
}
