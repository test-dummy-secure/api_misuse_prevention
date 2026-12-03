<?php

namespace App\Services\Gateway;

final class GatewayCapability
{
    /**
     * @param array<int, string> $resourceTypes
     * @param array<int, string> $authTypes
     * @param array<string, mixed> $features
     */
    public function __construct(
        public readonly string $type,
        public readonly string $label,
        public readonly string $description,
        public readonly bool $implemented,
        public readonly array $resourceTypes = [],
        public readonly array $authTypes = ['api_key'],
        public readonly array $features = [],
        public readonly string $status = 'planned',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'label' => $this->label,
            'description' => $this->description,
            'implemented' => $this->implemented,
            'status' => $this->status,
            'resource_types' => $this->resourceTypes,
            'auth_types' => $this->authTypes,
            'features' => $this->features,
        ];
    }
}
