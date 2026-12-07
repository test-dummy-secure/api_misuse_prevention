<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssessmentCredentialResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'environment_id' => $this->environment_id,
            'created_by' => $this->created_by,
            'name' => $this->name,
            'auth_type' => $this->auth_type,
            'header_name' => $this->header_name,
            'secret_hint' => $this->secret_hint,
            'has_secret' => ! empty($this->secret_hint) || $this->secret !== null,
            'description' => $this->description,
            'meta' => $this->meta,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
