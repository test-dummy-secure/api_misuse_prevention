<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiTestProfile extends Model
{
    protected $fillable = [
        'discovered_api_id',
        'profile',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'profile' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function discoveredApi(): BelongsTo
    {
        return $this->belongsTo(DiscoveredApi::class);
    }
}
