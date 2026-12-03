<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssessmentResult extends Model
{
    protected $fillable = [
        'assessment_run_id',
        'assessment_api_item_id',
        'security_test_definition_id',
        'status',
        'severity',
        'finding_classification',
        'summary',
        'impact',
        'recommendation',
        'raw_result',
        'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'raw_result' => 'array',
            'executed_at' => 'datetime',
        ];
    }

    public function assessmentRun(): BelongsTo
    {
        return $this->belongsTo(AssessmentRun::class);
    }

    public function apiItem(): BelongsTo
    {
        return $this->belongsTo(AssessmentApiItem::class, 'assessment_api_item_id');
    }

    public function testDefinition(): BelongsTo
    {
        return $this->belongsTo(SecurityTestDefinition::class, 'security_test_definition_id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(SecurityFinding::class);
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(FindingEvidence::class);
    }
}
