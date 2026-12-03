<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class GatewayResource extends Model
{
    protected $fillable = [
        'gateway_connection_id',
        'resource_type',
        'external_id',
        'payload',
        'checksum',
        'first_seen_at',
        'last_seen_at',
        'removed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function gatewayConnection(): BelongsTo
    {
        return $this->belongsTo(GatewayConnection::class);
    }

    public function discoveredApi(): HasOne
    {
        return $this->hasOne(DiscoveredApi::class);
    }
}
