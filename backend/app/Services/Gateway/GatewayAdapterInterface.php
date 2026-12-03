<?php

namespace App\Services\Gateway;

use App\Models\GatewayConnection;

use App\\Models\\GatewayConnection;\n\ninterface GatewayAdapterInterface
{
    /**
     * Verify read access to the gateway management API.
     *
     * @return array{status: string, message: string, latency_ms: int}
     */
    public function testConnection(GatewayConnection $connection): array;

    /**
     * Fetch every page of a gateway resource collection.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchResources(GatewayConnection $connection, string $resourceType): array;

    /**
     * Normalize a gateway resource into the internal discovery shape.
     *
     * @return array{resource_type: string, external_id: string, payload: array<string, mixed>, checksum: string}
     */
    public function normalize(array $resource, string $resourceType): array;
}

