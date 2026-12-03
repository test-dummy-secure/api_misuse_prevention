<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiCategoryMapping extends Model
{
    protected $fillable = [
        'discovered_api_id',
        'api_category_id',
        'confidence',
        'reasoning',
        'source',
        'assigned_by',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'decimal:2',
        ];
    }

    public function discoveredApi(): BelongsTo
    {
        return $this->belongsTo(DiscoveredApi::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ApiCategory::class, 'api_category_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
