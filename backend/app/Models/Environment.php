<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Environment extends Model
{
    protected $fillable = [
        'project_id',
        'name',
        'slug',
        'base_url',
        'description',
        'approval_status',
        'allow_active_testing',
        'risk_level',
    ];

    protected function casts(): array
    {
        return [
            'allow_active_testing' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function gatewayConnections(): HasMany
    {
        return $this->hasMany(GatewayConnection::class);
    }

    public function discoveredApis(): HasMany
    {
        return $this->hasMany(DiscoveredApi::class);
    }

    public function assessmentRuns(): HasMany
    {
        return $this->hasMany(AssessmentRun::class);
    }
}
