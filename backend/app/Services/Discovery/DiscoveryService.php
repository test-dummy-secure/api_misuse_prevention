<?php

namespace App\Services\Discovery;

use App\Models\ApiCategory;
use App\Models\ApiCategoryMapping;
use App\Models\DiscoveredApi;
use App\Models\DiscoverySyncRun;
use App\Models\GatewayConnection;
use App\Models\GatewayResource;
use App\Services\Analysis\CategorySuggester;
use App\Services\AuditService;
use App\Services\Gateway\Exceptions\GatewayException;
use App\Services\Gateway\Exceptions\GatewayResponseException;
use App\Services\Gateway\GatewayAdapterRegistry;
use App\Services\RedactionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class DiscoveryService
{
    public function __construct(
        private readonly GatewayAdapterRegistry $adapters,
        private readonly CategorySuggester $suggester,
        private readonly AuditService $audit,
        private readonly RedactionService $redaction,
    ) {
    }

    public function createSyncRun(GatewayConnection $connection, ?int $triggeredBy = null): DiscoverySyncRun
    {
        return $connection->syncRuns()->create([
            'triggered_by' => $triggeredBy,
            'status' => 'pending',
        ]);
    }

    public function sync(GatewayConnection $connection, ?int $triggeredBy = null): DiscoverySyncRun
    {
        return $this->executeSync($this->createSyncRun($connection, $triggeredBy));
    }

    public function executeSync(DiscoverySyncRun $run): DiscoverySyncRun
    {
        if ($run->status !== 'pending') {
            return $run;
        }

        $connection = $run->gatewayConnection()->first();

        if (! $connection) {
            return $run;
        }

        $now = Carbon::now();
        $run->update([
            'status' => 'running',
            'started_at' => $now,
            'error' => null,
        ]);

        $stats = [
            'routes_fetched' => 0,
            'services_fetched' => 0,
            'upstreams_fetched' => 0,
            'resources_new' => 0,
            'resources_changed' => 0,
            'new' => 0,
            'changed' => 0,
            'unchanged' => 0,
            'removed' => 0,
            'warnings' => [],
        ];

        $warnings = [];

        try {
            $adapter = $this->adapters->forConnection($connection);
            $routeRaw = $adapter->fetchResources($connection, 'routes');
            $routes = $this->normalizeMany($adapter, $routeRaw, 'routes');

            if ($routeRaw !== [] && $routes === []) {
                throw new GatewayResponseException('Gateway returned routes that could not be normalized.');
            }

            $stats['routes_fetched'] = count($routes);

            $services = [];
            $serviceRaw = [];
            $servicesFetched = false;

            try {
                $serviceRaw = $adapter->fetchResources($connection, 'services');
                $services = $this->normalizeMany($adapter, $serviceRaw, 'services');
                $servicesFetched = true;
                $stats['services_fetched'] = count($services);
            } catch (GatewayException $exception) {
                $warnings[] = 'services: '.$this->safeMessage($connection, $exception->getMessage());
            }

            $upstreams = [];
            $upstreamRaw = [];
            $upstreamsFetched = false;

            try {
                $upstreamRaw = $adapter->fetchResources($connection, 'upstreams');
                $upstreams = $this->normalizeMany($adapter, $upstreamRaw, 'upstreams');
                $upstreamsFetched = true;
                $stats['upstreams_fetched'] = count($upstreams);
            } catch (GatewayException $exception) {
                $warnings[] = 'upstreams: '.$this->safeMessage($connection, $exception->getMessage());
            }

            $routeResources = $this->persistGatewayResources($connection, 'routes', $routes, $now, $stats);
            $serviceResources = $servicesFetched
                ? $this->persistGatewayResources($connection, 'services', $services, $now, $stats)
                : null;
            $upstreamResources = $upstreamsFetched
                ? $this->persistGatewayResources($connection, 'upstreams', $upstreams, $now, $stats)
                : null;

            $serviceMap = $this->keyByExternalId($services);
            $upstreamMap = $this->keyByExternalId($upstreams);

            $this->syncDiscoveredApis(
                $connection,
                $routes,
                $routeResources,
                $serviceMap,
                $upstreamMap,
                $now,
                $stats
            );

            $this->markRemovedGatewayResources($connection, 'routes', array_keys($routeResources), $now);

            if ($serviceResources !== null) {
                $this->markRemovedGatewayResources($connection, 'services', array_keys($serviceResources), $now);
            }

            if ($upstreamResources !== null) {
                $this->markRemovedGatewayResources($connection, 'upstreams', array_keys($upstreamResources), $now);
            }

            $stats['warnings'] = $warnings;
            $status = $warnings === [] ? 'completed' : 'completed_with_warnings';

            $run->update([
                'status' => $status,
                'completed_at' => Carbon::now(),
                'stats' => $stats,
                'error' => null,
            ]);

            $connection->update([
                'status' => 'active',
                'last_sync_at' => Carbon::now(),
                'last_error' => null,
            ]);

            $this->audit->record(
                'discovery.sync.'.$status,
                $connection,
                [],
                ['sync_run_id' => $run->id, 'stats' => $stats],
                $run->triggered_by
            );
        } catch (GatewayException $exception) {
            $this->failRun($run, $connection, $exception, $stats, $warnings);
        } catch (Throwable $exception) {
            $this->failRun($run, $connection, $exception, $stats, $warnings);
        }

        return $run->fresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $normalized
     * @return array<string, GatewayResource>
     */
    private function persistGatewayResources(
        GatewayConnection $connection,
        string $resourceType,
        array $normalized,
        Carbon $now,
        array &$stats
    ): array {
        $map = [];

        foreach ($normalized as $item) {
            $externalId = (string) ($item['external_id'] ?? '');

            if ($externalId === '') {
                continue;
            }

            $existing = GatewayResource::query()
                ->where('gateway_connection_id', $connection->id)
                ->where('resource_type', $resourceType)
                ->where('external_id', $externalId)
                ->first();

            $resource = GatewayResource::updateOrCreate(
                [
                    'gateway_connection_id' => $connection->id,
                    'resource_type' => $resourceType,
                    'external_id' => $externalId,
                ],
                [
                    'payload' => $item['payload'],
                    'checksum' => $item['checksum'],
                    'first_seen_at' => $existing?->first_seen_at ?? $now,
                    'last_seen_at' => $now,
                    'removed_at' => null,
                ]
            );

            if ($existing === null) {
                $stats['resources_new']++;
            } elseif ($existing->checksum !== $item['checksum']) {
                $stats['resources_changed']++;
            }

            $map[$externalId] = $resource;
        }

        return $map;
    }

    /**
     * @param  array<int, array<string, mixed>>  $routes
     * @param  array<string, GatewayResource>  $routeResources
     * @param  array<string, array<string, mixed>>  $serviceMap
     * @param  array<string, array<string, mixed>>  $upstreamMap
     */
    private function syncDiscoveredApis(
        GatewayConnection $connection,
        array $routes,
        array $routeResources,
        array $serviceMap,
        array $upstreamMap,
        Carbon $now,
        array &$stats
    ): void {
        $seen = [];

        foreach ($routes as $route) {
            $externalId = (string) ($route['external_id'] ?? '');

            if ($externalId === '') {
                continue;
            }

            $seen[] = $externalId;
            $payload = is_array($route['payload'] ?? null) ? $route['payload'] : [];
            $serviceId = isset($payload['service_id']) ? (string) $payload['service_id'] : null;
            $service = $serviceId !== null ? ($serviceMap[$serviceId] ?? null) : null;
            $servicePayload = is_array($service['payload'] ?? null) ? $service['payload'] : [];

            $upstreamId = $payload['upstream_id'] ?? $servicePayload['upstream_id'] ?? null;
            $upstream = $upstreamId !== null && isset($upstreamMap[(string) $upstreamId])
                ? ($upstreamMap[(string) $upstreamId]['payload'] ?? null)
                : ($payload['upstream'] ?? $servicePayload['upstream'] ?? null);

            $methods = $this->stringList($payload['methods'] ?? ['*'], true);

            if ($methods === []) {
                $methods = ['*'];
            }

            $uris = $payload['uris'] ?? null;
            $rawPath = $payload['uri'] ?? (is_array($uris) ? ($uris[0] ?? null) : $uris) ?? '/';
            $path = Str::limit((string) $rawPath, 512, '');

            $rawName = $payload['name'] ?? $payload['desc'] ?? $path;
            $name = Str::limit((string) $rawName, 255, '');

            $hosts = $this->stringList($payload['hosts'] ?? $payload['host'] ?? []);
            $plugins = is_array($payload['plugins'] ?? null) ? $payload['plugins'] : [];
            $labels = is_array($payload['labels'] ?? null) ? $payload['labels'] : [];
            $description = isset($payload['desc']) || isset($payload['description'])
                ? (string) ($payload['desc'] ?? $payload['description'])
                : null;
            $status = isset($payload['status']) && (int) $payload['status'] === 0 ? 'disabled' : 'active';
            $exposure = $this->determineExposure($labels);

            $existing = DiscoveredApi::query()
                ->where('gateway_connection_id', $connection->id)
                ->where('external_route_id', $externalId)
                ->first();

            $isNew = $existing === null;
            $isChanged = $existing !== null && $existing->checksum !== $route['checksum'];

            $data = [
                'project_id' => $connection->project_id,
                'environment_id' => $connection->environment_id,
                'gateway_connection_id' => $connection->id,
                'gateway_resource_id' => $routeResources[$externalId]->id ?? null,
                'external_route_id' => $externalId,
                'name' => $name,
                'path' => $path,
                'methods' => $methods,
                'service_name' => isset($servicePayload['name'])
                    ? Str::limit((string) $servicePayload['name'], 191, '')
                    : ($payload['service_name'] ?? null),
                'service_id' => $serviceId !== null ? Str::limit($serviceId, 191, '') : null,
                'upstream' => is_array($upstream) ? $upstream : null,
                'plugins' => $plugins,
                'labels' => $labels,
                'hosts' => $hosts,
                'description' => $description,
                'exposure' => $exposure,
                'status' => $status,
                'checksum' => $route['checksum'],
                'first_discovered_at' => $existing?->first_discovered_at ?? $now,
                'last_discovered_at' => $now,
                'last_updated_at' => ($isNew || $isChanged) ? $now : ($existing?->last_updated_at ?? $now),
                'removed_from_gateway' => false,
                'removed_at' => null,
            ];

            if ($existing !== null) {
                $existing->update($data);
                $api = $existing;
            } else {
                $api = DiscoveredApi::create($data);
            }

            if ($isNew) {
                $stats['new']++;
            } elseif ($isChanged) {
                $stats['changed']++;
            } else {
                $stats['unchanged']++;
            }

            if ($isNew || $isChanged) {
                $this->applyCategorySuggestions($api);
            }
        }

        $removed = DiscoveredApi::query()
            ->where('gateway_connection_id', $connection->id)
            ->whereNotIn('external_route_id', $seen)
            ->where('status', '!=', 'removed_from_gateway')
            ->get();

        foreach ($removed as $api) {
            $api->update([
                'status' => 'removed_from_gateway',
                'removed_from_gateway' => true,
                'removed_at' => $now,
                'last_updated_at' => $now,
            ]);
        }

        $stats['removed'] = $removed->count();
    }

    private function applyCategorySuggestions(DiscoveredApi $api): void
    {
        $hasManualMapping = $api->categoryMappings()
            ->where('source', 'manual')
            ->exists();

        if ($hasManualMapping) {
            return;
        }

        $suggestions = $this->suggester->suggest($api);
        $categories = ApiCategory::query()
            ->whereIn('slug', array_column($suggestions, 'slug'))
            ->get()
            ->keyBy('slug');

        $autoCategoryIds = [];

        foreach ($suggestions as $suggestion) {
            $category = $categories->get($suggestion['slug']);

            if (! $category) {
                continue;
            }

            ApiCategoryMapping::updateOrCreate(
                [
                    'discovered_api_id' => $api->id,
                    'api_category_id' => $category->id,
                ],
                [
                    'confidence' => $suggestion['confidence'],
                    'reasoning' => $suggestion['reasoning'],
                    'source' => 'auto',
                    'assigned_by' => null,
                ]
            );

            $autoCategoryIds[] = $category->id;
        }

        $api->categoryMappings()
            ->where('source', 'auto')
            ->whereNotIn('api_category_id', $autoCategoryIds)
            ->delete();
    }

    /**
     * @param  array<int, array<string, mixed>>  $normalized
     * @return array<string, array<string, mixed>>
     */
    private function keyByExternalId(array $normalized): array
    {
        $map = [];

        foreach ($normalized as $item) {
            $externalId = (string) ($item['external_id'] ?? '');

            if ($externalId !== '') {
                $map[$externalId] = $item;
            }
        }

        return $map;
    }

    private function markRemovedGatewayResources(
        GatewayConnection $connection,
        string $resourceType,
        array $seenIds,
        Carbon $now
    ): void {
        GatewayResource::query()
            ->where('gateway_connection_id', $connection->id)
            ->where('resource_type', $resourceType)
            ->whereNotIn('external_id', $seenIds)
            ->whereNull('removed_at')
            ->update(['removed_at' => $now, 'updated_at' => $now]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeMany($adapter, array $raw, string $resourceType): array
    {
        $normalized = [];

        foreach ($raw as $resource) {
            if (! is_array($resource)) {
                continue;
            }

            $item = $adapter->normalize($resource, $resourceType);

            if (($item['external_id'] ?? '') !== '') {
                $normalized[] = $item;
            }
        }

        return $normalized;
    }

    private function determineExposure(array $labels): string
    {
        $exposure = strtolower((string) ($labels['exposure'] ?? ''));

        return in_array($exposure, ['internal', 'external', 'unknown'], true) ? $exposure : 'unknown';
    }

    /**
     * @return array<int, string>
     */
    private function stringList(mixed $value, bool $uppercase = false): array
    {
        $values = is_array($value) ? $value : [$value];

        return array_values(array_map(
            static fn ($item) => $uppercase ? strtoupper((string) $item) : (string) $item,
            array_filter($values, static fn ($item) => $item !== null && $item !== '')
        ));
    }

    private function failRun(
        DiscoverySyncRun $run,
        GatewayConnection $connection,
        Throwable $exception,
        array $stats,
        array $warnings
    ): void {
        $message = $this->safeMessage($connection, $exception->getMessage());
        $stats['warnings'] = $warnings;

        $run->update([
            'status' => 'failed',
            'completed_at' => Carbon::now(),
            'stats' => $stats,
            'error' => [
                'message' => $message,
                'type' => class_basename($exception),
            ],
        ]);

        $connection->update([
            'status' => 'error',
            'last_error' => $message,
        ]);

        Log::warning('Gateway discovery sync failed.', [
            'sync_run_id' => $run->id,
            'gateway_connection_id' => $connection->id,
            'message' => $message,
        ]);

        $this->audit->record(
            'discovery.sync.failed',
            $connection,
            [],
            ['sync_run_id' => $run->id, 'error' => $message, 'stats' => $stats],
            $run->triggered_by
        );
    }

    private function safeMessage(GatewayConnection $connection, string $message): string
    {
        return $this->redaction->sanitizeMessage($message, $this->connectionSecrets($connection));
    }

    /**
     * @return array<int, string>
     */
    private function connectionSecrets(GatewayConnection $connection): array
    {
        try {
            $credentials = $connection->credentials;
        } catch (Throwable) {
            return [];
        }

        if (! is_array($credentials)) {
            return [];
        }

        return array_values(array_filter($credentials, static fn ($value) => is_string($value) && strlen($value) >= 4));
    }
}
