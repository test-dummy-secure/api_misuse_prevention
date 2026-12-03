<?php

namespace App\Services\Gateway;

use App\Models\GatewayConnection;
use App\Services\Gateway\Exceptions\GatewayResponseException;

class UnsupportedGatewayAdapter implements GatewayAdapterInterface
{
    public function __construct(private readonly GatewayCapability $capability)
    {
    }

    public function testConnection(GatewayConnection $connection): array
    {
        throw new GatewayResponseException(
            "Gateway type [{$this->capability->type}] is registered but not yet implemented. ".
            'Configure an APISIX connection for live discovery, or use a supported adapter when available.'
        );
    }

    public function fetchResources(GatewayConnection $connection, string $resourceType): array
    {
        throw new GatewayResponseException(
            "Discovery is not implemented for gateway type [{$this->capability->type}] ({$resourceType})."
        );
    }

    public function normalize(array $resource, string $resourceType): array
    {
        return [
            'resource_type' => $resourceType,
            'external_id' => (string) ($resource['id'] ?? ''),
            'payload' => $resource,
            'checksum' => hash('sha256', json_encode($resource) ?: ''),
        ];
    }
}
