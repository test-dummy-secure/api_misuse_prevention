<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GatewayConnectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'environment_id' => $this->environment_id,
            'type' => $this->type,
            'name' => $this->name,
            'management_url' => $this->management_url,
            'auth_type' => $this->auth_type,
            'key_hint' => $this->key_hint,
            'has_credentials' => $this->key_hint !== null,
            'status' => $this->status,
            'last_sync_at' => $this->last_sync_at?->toIso8601String(),
            'last_error' => $this->last_error,
            'settings' => $this->settings,
            'project' => $this->whenLoaded('project', fn () => [
                'id' => $this->project->id,
                'name' => $this->project->name,
            ]),
            'environment' => $this->whenLoaded('environment', fn () => $this->environment ? [
                'id' => $this->environment->id,
                'name' => $this->environment->name,
            ] : null),
            'discovered_apis_count' => $this->whenCounted('discoveredApis'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
