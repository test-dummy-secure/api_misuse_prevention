<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiscoveredApi extends Model
{
    protected $fillable = [
        'project_id',
        'environment_id',
        'gateway_connection_id',
        'gateway_resource_id',
        'external_route_id',
        'name',
        'path',
        'methods',
        'service_name',
        'service_id',
        'upstream',
        'plugins',
        'labels',
        'hosts',
        'description',
        'exposure',
        'status',
        'checksum',
        'notes',
        'first_discovered_at',
        'last_discovered_at',
        'last_updated_at',
        'removed_from_gateway',
        'removed_at',
    ];

    protected function casts(): array
    {
        return [
            'methods' => 'array',
            'upstream' => 'array',
            'plugins' => 'array',
            'labels' => 'array',
            'hosts' => 'array',
            'removed_from_gateway' => 'boolean',
            'first_discovered_at' => 'datetime',
            'last_discovered_at' => 'datetime',
            'last_updated_at' => 'datetime',
            'removed_at' => 'datetime',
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

    public function gatewayConnection(): BelongsTo
    {
        return $this->belongsTo(GatewayConnection::class);
    }

    public function gatewayResource(): BelongsTo
    {
        return $this->belongsTo(GatewayResource::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(ApiCategory::class, 'api_category_mappings')
            ->withPivot(['confidence', 'reasoning', 'source', 'assigned_by'])
            ->withTimestamps();
    }

    public function categoryMappings(): HasMany
    {
        return $this->hasMany(ApiCategoryMapping::class);
    }

    public function testProfile()
    {
        return $this->hasOne(ApiTestProfile::class);
    }

    public function assessmentItems(): HasMany
    {
        return $this->hasMany(AssessmentApiItem::class);
    }

    public function assessmentResults()
    {
        return $this->hasManyThrough(
            AssessmentResult::class,
            AssessmentApiItem::class,
            'discovered_api_id',
            'assessment_api_item_id'
        );
    }

    public function findings(): HasMany
    {
        return $this->hasMany(SecurityFinding::class);
    }
}
