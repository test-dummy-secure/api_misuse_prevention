<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FindingEvidence extends Model
{
    protected $fillable = [
        'security_finding_id',
        'assessment_result_id',
        'type',
        'redacted_request',
        'redacted_response',
        'metadata',
        'artifact_path',
    ];

    protected function casts(): array
    {
        return [
            'redacted_request' => 'array',
            'redacted_response' => 'array',
            'metadata' => 'array',
        ];
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(SecurityFinding::class, 'security_finding_id');
    }

    public function assessmentResult(): BelongsTo
    {
        return $this->belongsTo(AssessmentResult::class);
    }
}
