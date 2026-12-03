<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'owner_id',
        'status',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class);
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

    public function reports(): HasMany
    {
        return $this->hasMany(ProjectReport::class);
    }
}
