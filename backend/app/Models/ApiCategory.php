<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApiCategory extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'description',
        'is_system',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    public function discoveredApis(): BelongsToMany
    {
        return $this->belongsToMany(DiscoveredApi::class, 'api_category_mappings')
            ->withPivot(['confidence', 'reasoning', 'source', 'assigned_by'])
            ->withTimestamps();
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ApiCategoryMapping::class);
    }
}
