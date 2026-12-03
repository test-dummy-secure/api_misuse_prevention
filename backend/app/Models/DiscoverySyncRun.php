<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscoverySyncRun extends Model
{
    protected $fillable = [
        'gateway_connection_id',
        'triggered_by',
        'status',
        'started_at',
        'completed_at',
        'stats',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'stats' => 'array',
            'error' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function gatewayConnection(): BelongsTo
    {
        return $this->belongsTo(GatewayConnection::class);
    }

    public function triggerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
