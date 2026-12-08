<?php

namespace App\Services\Gateway;

use App\Models\GatewayConnection;
use App\Services\Gateway\Exceptions\GatewayResponseException;
use InvalidArgumentException;

class GatewayAdapterRegistry
{
    /** @var array<string, GatewayCapability> */
    private array $capabilities = [];

    /** @var array<string, class-string<GatewayAdapterInterface>> */
    private array $adapters = [];

    public function __construct()
    {
        $this->registerMany();
    }

    public function forConnection(GatewayConnection $connection): GatewayAdapterInterface
    {
        return $this->forType((string) $connection->type);
    }

    public function forType(string $type): GatewayAdapterInterface
    {
        $capability = $this->capabilities[$type] ?? null;

        if (! $capability) {
            throw new GatewayResponseException("Unsupported gateway type [{$type}].");
        }

        $adapterClass = $this->adapters[$type] ?? null;

        if (! $adapterClass || ! $capability->implemented) {
            return new UnsupportedGatewayAdapter($capability);
        }

        $adapter = app($adapterClass);

        if (! $adapter instanceof GatewayAdapterInterface) {
            throw new InvalidArgumentException("Adapter for [{$type}] must implement GatewayAdapterInterface.");
        }

        return $adapter;
    }

    /** @return array<int, array<string, mixed>> */
    public function catalog(): array
    {
        return array_values(array_map(
            static fn (GatewayCapability $capability) => $capability->toArray(),
            $this->capabilities
        ));
    }

    /** @return array<int, string> */
    public function supportedTypes(): array
    {
        return array_keys($this->capabilities);
    }

    public function isImplemented(string $type): bool
    {
        return ($this->capabilities[$type] ?? null)?->implemented === true;
    }

    public function capability(string $type): ?GatewayCapability
    {
        return $this->capabilities[$type] ?? null;
    }

    private function register(string $type, GatewayCapability $capability, ?string $adapterClass = null): void
    {
        $this->capabilities[$type] = $capability;

        if ($adapterClass !== null) {
            $this->adapters[$type] = $adapterClass;
        }
    }

    private function registerMany(): void
    {
        $this->register('apisix', new GatewayCapability(
            type: 'apisix',
            label: 'Apache APISIX',
            description: 'APISIX Admin API discovery for routes, services, and upstreams.',
            implemented: true,
            resourceTypes: ['routes', 'services', 'upstreams'],
            authTypes: ['api_key'],
            features: ['test_connection', 'sync', 'route_normalization', 'service_upstream_enrichment'],
            status: 'implemented',
        ), ApisixAdapter::class);

        $this->register('aws_api_gateway', new GatewayCapability(
            type: 'aws_api_gateway',
            label: 'AWS API Gateway',
            description: 'AWS API Gateway HTTP API (v2) discovery for routes, stages, and integrations (read-only management API).',
            implemented: true,
            resourceTypes: ['routes', 'stages', 'integrations'],
            authTypes: ['aws_access_key'],
            features: ['test_connection', 'sync', 'route_normalization', 'stage_metadata'],
            status: 'implemented',
        ), AwsApiGatewayAdapter::class);

        $planned = [
            ['kong', 'Kong Gateway', 'Kong Admin API/Konnect services, routes, plugins, consumers.', ['services', 'routes', 'plugins', 'consumers']],
            ['azure_apim', 'Azure API Management', 'Azure APIM APIs, operations, products, policies, revisions.', ['apis', 'operations', 'products', 'policies']],
            ['apigee', 'Google Apigee', 'Apigee proxies, products, environments, revisions, deployments.', ['proxies', 'products', 'environments', 'revisions']],
            ['nginx', 'NGINX', 'NGINX/NGINX Plus/ACM management API discovery (capability-dependent).', ['routes', 'services', 'upstreams', 'policies']],
            ['tyk', 'Tyk', 'Tyk Gateway/Dashboard APIs, policies, and keys metadata.', ['apis', 'policies', 'upstreams']],
            ['gravitee', 'Gravitee', 'Gravitee APIs, plans, and gateway metadata.', ['apis', 'plans', 'endpoints']],
            ['wso2', 'WSO2 API Manager', 'WSO2 publisher/devportal APIs and operations.', ['apis', 'operations', 'policies']],
            ['mulesoft', 'MuleSoft Anypoint', 'Anypoint API Manager assets, policies, and environments.', ['apis', 'policies', 'environments']],
            ['istio', 'Istio / Service Mesh', 'Control-plane API resources and virtual services (no app-code scanning).', ['virtual_services', 'gateways', 'routes']],
            ['envoy_gateway', 'Envoy Gateway', 'Kubernetes Gateway API/Envoy control-plane resources.', ['gateways', 'routes', 'services']],
            ['cloudflare', 'Cloudflare API Gateway', 'Cloudflare API Gateway/zone route metadata.', ['routes', 'schemas', 'policies']],
            ['akamai', 'Akamai API Gateway', 'Akamai API endpoint and policy metadata.', ['apis', 'endpoints', 'policies']],
            ['generic_http', 'Generic HTTP Management API', 'Profile-based custom management API mapping; requires explicit mapping.', ['resources']],
        ];

        foreach ($planned as [$type, $label, $description, $resourceTypes]) {
            $this->register($type, new GatewayCapability(
                type: $type,
                label: $label,
                description: $description,
                implemented: false,
                resourceTypes: $resourceTypes,
                authTypes: ['api_key', 'oauth2', 'token', 'custom'],
                features: ['capability_declared'],
                status: 'planned',
            ));
        }
    }
}
