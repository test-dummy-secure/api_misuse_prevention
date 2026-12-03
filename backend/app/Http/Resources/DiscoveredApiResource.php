<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DiscoveredApiResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'environment_id' => $this->environment_id,
            'gateway_connection_id' => $this->gateway_connection_id,
            'gateway_resource_id' => $this->gateway_resource_id,
            'external_route_id' => $this->external_route_id,
            'name' => $this->name,
            'path' => $this->path,
            'methods' => $this->methods ?? [],
            'service_name' => $this->service_name,
            'service_id' => $this->service_id,
            'upstream' => $this->upstream,
            'plugins' => $this->plugins ?? [],
            'labels' => $this->labels ?? [],
            'hosts' => $this->hosts ?? [],
            'description' => $this->description,
            'exposure' => $this->exposure,
            'status' => $this->status,
            'checksum' => $this->checksum,
            'notes' => $this->notes,
            'first_discovered_at' => $this->first_discovered_at?->toIso8601String(),
            'last_discovered_at' => $this->last_discovered_at?->toIso8601String(),
            'last_updated_at' => $this->last_updated_at?->toIso8601String(),
            'removed_from_gateway' => (bool) $this->removed_from_gateway,
            'removed_at' => $this->removed_at?->toIso8601String(),
            'categories' => $this->whenLoaded('categories', fn () => $this->categories->map(fn ($category) => [
                'id' => $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'confidence' => $category->pivot->confidence !== null ? (float) $category->pivot->confidence : null,
                'reasoning' => $category->pivot->reasoning,
                'source' => $category->pivot->source,
            ])->values()),
            'project' => $this->whenLoaded('project', fn () => [
                'id' => $this->project->id,
                'name' => $this->project->name,
            ]),
            'environment' => $this->whenLoaded('environment', fn () => $this->environment ? [
                'id' => $this->environment->id,
                'name' => $this->environment->name,
            ] : null),
            'gateway_connection' => $this->whenLoaded('gatewayConnection', fn () => [
                'id' => $this->gatewayConnection->id,
                'name' => $this->gatewayConnection->name,
                'type' => $this->gatewayConnection->type,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
