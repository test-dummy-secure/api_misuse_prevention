<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EnvironmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'base_url' => $this->base_url,
            'description' => $this->description,
            'approval_status' => $this->approval_status,
            'allow_active_testing' => (bool) $this->allow_active_testing,
            'risk_level' => $this->risk_level,
            'gateway_connections_count' => $this->whenCounted('gatewayConnections'),
            'discovered_apis_count' => $this->whenCounted('discoveredApis'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
