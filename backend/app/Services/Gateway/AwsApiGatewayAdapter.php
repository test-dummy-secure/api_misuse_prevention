<?php

namespace App\Services\Gateway;

use App\Models\GatewayConnection;
use App\Services\Gateway\Exceptions\GatewayAuthenticationException;
use App\Services\Gateway\Exceptions\GatewayConnectionException;
use App\Services\Gateway\Exceptions\GatewayException;
use App\Services\Gateway\Exceptions\GatewayResponseException;
use Aws\ApiGatewayV2\ApiGatewayV2Client;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Log;
use Throwable;

class AwsApiGatewayAdapter implements GatewayAdapterInterface
{
    private const RESOURCE_TYPES = ['routes', 'stages', 'integrations'];

    public function testConnection(GatewayConnection $connection): array
    {
        $started = hrtime(true);
        $client = $this->makeClient($connection);
        $apiId = $this->apiId($connection);

        try {
            $result = $client->getApi([
                'ApiId' => $apiId,
            ]);
        } catch (AwsException $exception) {
            throw $this->mapAwsException($exception, 'test AWS API Gateway connection');
        } catch (Throwable $exception) {
            throw new GatewayConnectionException('Could not connect to AWS API Gateway: '.$this->safeExceptionMessage($exception), 0, $exception);
        }

        $latency = (int) round((hrtime(true) - $started) / 1_000_000);
        $name = is_string($result['Name'] ?? null) ? $result['Name'] : $apiId;
        $protocol = is_string($result['ProtocolType'] ?? null) ? $result['ProtocolType'] : 'HTTP';

        return [
            'status' => 'ok',
            'message' => "AWS API Gateway ({$protocol}) API [{$name}] is reachable.",
            'latency_ms' => $latency,
        ];
    }

    public function fetchResources(GatewayConnection $connection, string $resourceType): array
    {
        if (! in_array($resourceType, self::RESOURCE_TYPES, true)) {
            throw new GatewayResponseException("Unsupported AWS API Gateway resource type [{$resourceType}].");
        }

        $client = $this->makeClient($connection);
        $apiId = $this->apiId($connection);

        try {
            $items = match ($resourceType) {
                'routes' => $this->fetchRoutes($client, $apiId),
                'stages' => $this->fetchStages($client, $apiId),
                'integrations' => $this->fetchIntegrations($client, $apiId),
                default => [],
            };
        } catch (AwsException $exception) {
            throw $this->mapAwsException($exception, "fetch AWS API Gateway {$resourceType}");
        } catch (GatewayException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new GatewayResponseException('AWS API Gateway request failed: '.$this->safeExceptionMessage($exception), 0, $exception);
        }

        Log::info('AWS API Gateway resource fetch completed.', [
            'gateway_connection_id' => $connection->id,
            'resource_type' => $resourceType,
            'count' => count($items),
        ]);

        return $items;
    }

    public function normalize(array $resource, string $resourceType): array
    {
        $payload = $this->normalizePayload($resource, $resourceType);
        $externalId = $this->extractExternalId($payload, $resourceType);

        if ($externalId !== '' && ! isset($payload['id'])) {
            $payload['id'] = $externalId;
        }

        $canonical = $this->canonicalize($payload);
        $encoded = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'resource_type' => $resourceType,
            'external_id' => $externalId,
            'payload' => $payload,
            'checksum' => hash('sha256', $encoded !== false ? $encoded : serialize($canonical)),
        ];
    }

    private function makeClient(GatewayConnection $connection): ApiGatewayV2Client
    {
        if (! class_exists(ApiGatewayV2Client::class)) {
            throw new GatewayResponseException('AWS SDK for PHP is not installed. Run composer require aws/aws-sdk-php.');
        }

        $credentials = $this->credentials($connection);
        $settings = $this->settings($connection);
        $region = trim((string) ($settings['region'] ?? ''));

        if ($region === '') {
            throw new GatewayResponseException('AWS region is required (settings.region).');
        }

        $config = [
            'version' => 'latest',
            'region' => $region,
            'credentials' => [
                'key' => $credentials['access_key_id'],
                'secret' => $credentials['secret_access_key'],
            ],
            'http' => [
                'connect_timeout' => max(1, (int) config('services.aws_api_gateway.connect_timeout', 5)),
                'timeout' => max(1, (int) config('services.aws_api_gateway.timeout', 15)),
            ],
        ];

        $sessionToken = trim((string) ($credentials['session_token'] ?? ''));
        if ($sessionToken !== '') {
            $config['credentials']['token'] = $sessionToken;
        }

        $endpoint = trim((string) ($settings['endpoint'] ?? ''));
        if ($endpoint !== '') {
            $config['endpoint'] = $endpoint;
        }

        return new ApiGatewayV2Client($config);
    }

    /**
     * @return array{access_key_id: string, secret_access_key: string, session_token?: string}
     */
    private function credentials(GatewayConnection $connection): array
    {
        $credentials = $connection->credentials;

        if (! is_array($credentials)) {
            throw new GatewayAuthenticationException('No AWS credentials are configured for this connection.');
        }

        $accessKeyId = trim((string) ($credentials['access_key_id'] ?? $credentials['key'] ?? ''));
        $secretAccessKey = (string) ($credentials['secret_access_key'] ?? $credentials['secret'] ?? '');
        $sessionToken = (string) ($credentials['session_token'] ?? $credentials['token'] ?? '');

        if ($accessKeyId === '' || trim($secretAccessKey) === '') {
            throw new GatewayAuthenticationException('AWS access key ID and secret access key are required.');
        }

        $resolved = [
            'access_key_id' => $accessKeyId,
            'secret_access_key' => $secretAccessKey,
        ];

        if (trim($sessionToken) !== '') {
            $resolved['session_token'] = $sessionToken;
        }

        return $resolved;
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(GatewayConnection $connection): array
    {
        $settings = $connection->settings;

        return is_array($settings) ? $settings : [];
    }

    private function apiId(GatewayConnection $connection): string
    {
        $settings = $this->settings($connection);
        $apiId = trim((string) ($settings['api_id'] ?? ''));

        if ($apiId === '') {
            throw new GatewayResponseException('AWS API ID is required (settings.api_id).');
        }

        return $apiId;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchRoutes(ApiGatewayV2Client $client, string $apiId): array
    {
        $items = [];
        $nextToken = null;

        do {
            $params = ['ApiId' => $apiId, 'MaxResults' => '100'];
            if ($nextToken !== null) {
                $params['NextToken'] = $nextToken;
            }

            $result = $client->getRoutes($params);
            foreach (($result['Items'] ?? []) as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                } elseif ($item instanceof \ArrayAccess) {
                    $items[] = $item->toArray();
                }
            }

            $nextToken = $result['NextToken'] ?? null;
            $nextToken = is_string($nextToken) && $nextToken !== '' ? $nextToken : null;
        } while ($nextToken !== null);

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchStages(ApiGatewayV2Client $client, string $apiId): array
    {
        $items = [];
        $nextToken = null;

        do {
            $params = ['ApiId' => $apiId, 'MaxResults' => '100'];
            if ($nextToken !== null) {
                $params['NextToken'] = $nextToken;
            }

            $result = $client->getStages($params);
            foreach (($result['Items'] ?? []) as $item) {
                $items[] = is_array($item) ? $item : (is_object($item) && method_exists($item, 'toArray') ? $item->toArray() : (array) $item);
            }

            $nextToken = $result['NextToken'] ?? null;
            $nextToken = is_string($nextToken) && $nextToken !== '' ? $nextToken : null;
        } while ($nextToken !== null);

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchIntegrations(ApiGatewayV2Client $client, string $apiId): array
    {
        $items = [];
        $nextToken = null;

        do {
            $params = ['ApiId' => $apiId, 'MaxResults' => '100'];
            if ($nextToken !== null) {
                $params['NextToken'] = $nextToken;
            }

            $result = $client->getIntegrations($params);
            foreach (($result['Items'] ?? []) as $item) {
                $items[] = is_array($item) ? $item : (is_object($item) && method_exists($item, 'toArray') ? $item->toArray() : (array) $item);
            }

            $nextToken = $result['NextToken'] ?? null;
            $nextToken = is_string($nextToken) && $nextToken !== '' ? $nextToken : null;
        } while ($nextToken !== null);

        return $items;
    }

    /**
     * @param array<string, mixed> $resource
     * @return array<string, mixed>
     */
    private function normalizePayload(array $resource, string $resourceType): array
    {
        return match ($resourceType) {
            'routes' => $this->normalizeRoute($resource),
            'stages' => $this->normalizeStage($resource),
            'integrations' => $this->normalizeIntegration($resource),
            default => $resource,
        };
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function normalizeRoute(array $route): array
    {
        $routeKey = trim((string) ($route['RouteKey'] ?? ''));
        $routeId = trim((string) ($route['RouteId'] ?? ''));
        [$methods, $path] = $this->parseRouteKey($routeKey);

        $name = $routeKey !== '' ? $routeKey : ($routeId !== '' ? $routeId : 'aws-route');
        $description = null;
        if ($routeKey === '$default') {
            $description = 'AWS HTTP API $default catch-all route.';
        }

        return [
            'id' => $routeId !== '' ? $routeId : $name,
            'name' => $name,
            'uri' => $path,
            'methods' => $methods,
            'status' => ($route['ApiGatewayManaged'] ?? false) ? 1 : 1,
            'desc' => $description,
            'plugins' => [],
            'labels' => array_filter([
                'gateway' => 'aws_api_gateway',
                'protocol' => 'http_v2',
                'aws_route_key' => $routeKey !== '' ? $routeKey : null,
                'authorization_type' => isset($route['AuthorizationType']) ? (string) $route['AuthorizationType'] : null,
            ], static fn ($value) => $value !== null && $value !== ''),
            'hosts' => [],
            'service_id' => isset($route['Target']) ? (string) $route['Target'] : null,
            'upstream' => null,
            'aws' => [
                'route_id' => $routeId,
                'route_key' => $routeKey,
                'target' => $route['Target'] ?? null,
                'authorization_type' => $route['AuthorizationType'] ?? null,
                'authorizer_id' => $route['AuthorizerId'] ?? null,
                'api_key_required' => $route['ApiKeyRequired'] ?? null,
                'operation_name' => $route['OperationName'] ?? null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $stage
     * @return array<string, mixed>
     */
    private function normalizeStage(array $stage): array
    {
        $name = trim((string) ($stage['StageName'] ?? ''));

        return [
            'id' => $name,
            'name' => $name,
            'aws' => $stage,
        ];
    }

    /**
     * @param array<string, mixed> $integration
     * @return array<string, mixed>
     */
    private function normalizeIntegration(array $integration): array
    {
        $id = trim((string) ($integration['IntegrationId'] ?? ''));

        return [
            'id' => $id,
            'name' => $id,
            'uri' => $integration['IntegrationUri'] ?? null,
            'aws' => $integration,
        ];
    }

    /**
     * @return array{0: array<int, string>, 1: string}
     */
    private function parseRouteKey(string $routeKey): array
    {
        $routeKey = trim($routeKey);

        if ($routeKey === '' || $routeKey === '$default') {
            return [['ANY'], '/*'];
        }

        $parts = preg_split('/\s+/', $routeKey, 2);
        $method = strtoupper(trim((string) ($parts[0] ?? 'ANY')));
        $path = trim((string) ($parts[1] ?? ''));

        if ($path === '') {
            // No path segment; treat token as path when it looks like a path.
            if (str_starts_with($method, '/')) {
                return [['ANY'], $method];
            }

            return [[$method !== '' ? $method : 'ANY'], '/*'];
        }

        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        return [[$method !== '' ? $method : 'ANY'], $path];
    }

    private function extractExternalId(array $payload, string $resourceType): string
    {
        $candidate = $payload['id'] ?? $payload['RouteId'] ?? $payload['StageName'] ?? $payload['IntegrationId'] ?? null;

        if (is_int($candidate)) {
            return (string) $candidate;
        }

        if (is_string($candidate) && trim($candidate) !== '') {
            return trim($candidate);
        }

        return '';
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

    private function mapAwsException(AwsException $exception, string $action): GatewayException
    {
        $status = $exception->getStatusCode();
        $awsCode = (string) ($exception->getAwsErrorCode() ?? '');
        $message = $this->safeExceptionMessage($exception);

        if ($status === 401 || $status === 403 || in_array($awsCode, ['AccessDeniedException', 'UnrecognizedClientException', 'InvalidSignatureException', 'ExpiredTokenException'], true)) {
            return new GatewayAuthenticationException(
                "AWS denied access while trying to {$action}. Check IAM credentials/permissions (apigateway:GET) and region/API ID. ({$awsCode})",
                $status ?: 0,
                $exception
            );
        }

        if ($status === 404 || $awsCode === 'NotFoundException') {
            return new GatewayResponseException(
                "AWS API Gateway resource was not found while trying to {$action}. Check region, API ID, and stage.",
                $status ?: 404,
                $exception
            );
        }

        if ($status === 429 || $awsCode === 'TooManyRequestsException') {
            return new GatewayResponseException(
                "AWS API Gateway throttled the request while trying to {$action}. Try again later.",
                $status ?: 429,
                $exception
            );
        }

        return new GatewayConnectionException(
            "AWS API Gateway request failed while trying to {$action}: {$awsCode}".($message !== '' ? " {$message}" : ''),
            $status ?: 0,
            $exception
        );
    }

    private function safeExceptionMessage(Throwable $exception): string
    {
        $message = trim($exception->getMessage());
        $message = preg_replace('/AWS_ACCESS_KEY_ID[^\s]*/i', '[redacted]', $message) ?? $message;
        $message = preg_replace('/AWS_SECRET_ACCESS_KEY[^\s]*/i', '[redacted]', $message) ?? $message;
        $message = preg_replace('/(AccessKeyId=)[^&\s]+/i', '$1[redacted]', $message) ?? $message;
        $message = preg_replace('/(Signature=)[^&\s]+/i', '$1[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 500);
    }
}
