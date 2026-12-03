<?php

namespace App\Services\Gateway;

use App\Models\GatewayConnection;
use App\Services\Gateway\Exceptions\GatewayAuthenticationException;
use App\Services\Gateway\Exceptions\GatewayConnectionException;
use App\Services\Gateway\Exceptions\GatewayResponseException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ApisixAdapter implements GatewayAdapterInterface
{
    private const RESOURCE_TYPES = ['routes', 'services', 'upstreams'];

    public function testConnection(GatewayConnection $connection): array
    {
        $started = hrtime(true);

        $this->fetchPage($connection, 'routes', 1, 10);

        $latency = (int) round((hrtime(true) - $started) / 1_000_000);

        return [
            'status' => 'ok',
            'message' => 'APISIX Admin API is reachable.',
            'latency_ms' => $latency,
        ];
    }

    public function fetchResources(GatewayConnection $connection, string $resourceType): array
    {
        if (! in_array($resourceType, self::RESOURCE_TYPES, true)) {
            throw new GatewayResponseException("Unsupported APISIX resource type [{$resourceType}].");
        }

        $page = 1;
        $pageSize = max(10, min(100, (int) config('services.apisix.page_size', 100)));
        $maxPages = 100;
        $collected = [];
        $total = null;

        do {
            $result = $this->fetchPage($connection, $resourceType, $page, $pageSize);
            $items = $result['items'];
            $total = $result['total'];

            foreach ($items as $item) {
                $collected[] = $item;
            }

            if ($items === []) {
                break;
            }

            if ($total !== null && count($collected) >= $total) {
                break;
            }

            if ($total === null && count($items) < $pageSize) {
                break;
            }

            $page++;
        } while ($page <= $maxPages);

        Log::info('APISIX resource fetch completed.', [
            'gateway_connection_id' => $connection->id,
            'resource_type' => $resourceType,
            'count' => count($collected),
            'pages' => $page,
        ]);

        return $collected;
    }

    public function normalize(array $resource, string $resourceType): array
    {
        $value = $resource['value'] ?? $resource;

        if (! is_array($value)) {
            $value = [];
        }

        $externalId = $this->extractExternalId($resource, $value);

        if ($externalId !== '' && ! isset($value['id'])) {
            $value['id'] = $externalId;
        }

        $canonical = $this->canonicalize($value);
        $encoded = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'resource_type' => $resourceType,
            'external_id' => $externalId,
            'payload' => $value,
            'checksum' => hash('sha256', $encoded !== false ? $encoded : serialize($canonical)),
        ];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int|null}
     */
    private function fetchPage(GatewayConnection $connection, string $resourceType, int $page, int $pageSize): array
    {
        $apiKey = $this->resolveApiKey($connection);
        $url = $this->resourceUrl($connection, $resourceType);

        try {
            $response = Http::withHeaders([
                'X-API-KEY' => $apiKey,
                'Accept' => 'application/json',
            ])
                ->connectTimeout(max(1, (int) config('services.apisix.connect_timeout', 5)))
                ->timeout(max(1, (int) config('services.apisix.timeout', 10)))
                ->get($url, [
                    'page' => $page,
                    'page_size' => $pageSize,
                ]);
        } catch (ConnectionException $exception) {
            throw new GatewayConnectionException(
                'Could not reach the APISIX Admin API. Check the management URL, network and gateway availability.',
                0,
                $exception
            );
        }

        $status = $response->status();

        if ($status === 401 || $status === 403) {
            throw new GatewayAuthenticationException(
                'APISIX rejected the API key. Verify the viewer/admin key and read permission.'
            );
        }

        if ($status === 404) {
            throw new GatewayResponseException('APISIX Admin API resource was not found (HTTP 404).', $status);
        }

        if (! $response->successful()) {
            throw new GatewayResponseException("APISIX Admin API request failed with HTTP {$status}.", $status);
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new GatewayResponseException('APISIX Admin API returned a non-JSON or unexpected response.');
        }

        return [
            'items' => $this->extractList($body),
            'total' => $this->extractTotal($body),
        ];
    }

    private function resolveApiKey(GatewayConnection $connection): string
    {
        $credentials = $connection->credentials;

        if (! is_array($credentials)) {
            throw new GatewayAuthenticationException('No gateway credentials are configured.');
        }

        $apiKey = $credentials['api_key']
            ?? $credentials['admin_key']
            ?? $credentials['key']
            ?? null;

        if (! is_string($apiKey) || $apiKey === '') {
            throw new GatewayAuthenticationException('No APISIX API key is configured for this connection.');
        }

        return $apiKey;
    }

    private function resourceUrl(GatewayConnection $connection, string $resourceType): string
    {
        $base = rtrim($connection->management_url, '/');
        $path = (string) parse_url($base, PHP_URL_PATH);

        if (! str_contains($path, '/apisix/admin')) {
            $base .= '/apisix/admin';
        }

        return $base.'/'.$resourceType;
    }

    /**
     * Tolerate APISIX v3 {total,list}, legacy {node:{nodes}} and plain array responses.
     *
     * @return array<int, array<string, mixed>>
     */
    private function extractList(array $body): array
    {
        $list = $body['list'] ?? null;

        if ($list === null && isset($body['node']['nodes'])) {
            $list = $body['node']['nodes'];
        }

        if ($list === null && array_is_list($body)) {
            $list = $body;
        }

        if (! is_array($list)) {
            return [];
        }

        if (! array_is_list($list)) {
            $list = isset($list['value']) ? [$list] : array_values($list);
        }

        $items = [];

        foreach ($list as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function extractTotal(array $body): ?int
    {
        if (isset($body['total']) && is_numeric($body['total'])) {
            return (int) $body['total'];
        }

        if (isset($body['node']['total']) && is_numeric($body['node']['total'])) {
            return (int) $body['node']['total'];
        }

        return null;
    }

    private function extractExternalId(array $resource, array $value): string
    {
        $candidate = $resource['id']
            ?? $resource['key']
            ?? $value['id']
            ?? $value['name']
            ?? null;

        if (is_int($candidate)) {
            return (string) $candidate;
        }

        if (! is_string($candidate) || trim($candidate) === '') {
            return '';
        }

        $candidate = trim($candidate);

        if (str_contains($candidate, '/')) {
            $parts = array_values(array_filter(explode('/', $candidate), static fn ($part) => $part !== ''));

            return (string) end($parts);
        }

        return $candidate;
    }

    private function canonicalize(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(
                fn ($item) => is_array($item) ? $this->canonicalize($item) : $item,
                $value
            );
        }

        ksort($value);

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }
}
