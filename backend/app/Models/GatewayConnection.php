<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GatewayConnection extends Model
{
    protected $fillable = [
        'project_id',
        'environment_id',
        'type',
        'name',
        'management_url',
        'auth_type',
        'credentials',
        'key_hint',
        'status',
        'last_sync_at',
        'last_error',
        'settings',
    ];

    protected $hidden = [
        'credentials',
    ];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'last_sync_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    public function resources(): HasMany
    {
        return $this->hasMany(GatewayResource::class);
    }

    public function discoveredApis(): HasMany
    {
        return $this->hasMany(DiscoveredApi::class);
    }

    public function syncRuns(): HasMany
    {
        return $this->hasMany(DiscoverySyncRun::class);
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->project !== null && $this->project->owner_id === $user->id;
    }
}
