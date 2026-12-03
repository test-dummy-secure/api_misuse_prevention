<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Http\Requests\GatewayConnectionFilterRequest;
use App\Http\Requests\GatewayConnectionRequest;
use App\Http\Resources\DiscoverySyncRunResource;
use App\Http\Resources\GatewayConnectionResource;
use App\Jobs\SyncGatewayConnection as SyncGatewayConnectionJob;
use App\Models\GatewayConnection;
use App\Models\Project;
use App\Services\AuditService;
use App\Services\Discovery\DiscoveryService;
use App\Services\Gateway\Exceptions\GatewayException;
use App\Services\Gateway\GatewayAdapterRegistry;
use App\Services\RedactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class GatewayConnectionController extends Controller
{
    use EnsuresOwnership;

    public function __construct(
        private readonly AuditService $audit,
        private readonly DiscoveryService $discovery,
        private readonly GatewayAdapterRegistry $adapters,
        private readonly RedactionService $redaction,
    ) {
    }

    public function index(GatewayConnectionFilterRequest $request): JsonResponse
    {
        $data = $request->validated();
        $projectIds = Project::query()
            ->where('owner_id', $request->user()->id)
            ->pluck('id');

        $query = GatewayConnection::query()
            ->whereIn('project_id', $projectIds)
            ->with(['project:id,name', 'environment:id,name'])
            ->withCount('discoveredApis');

        if (! empty($data['project_id'])) {
            $query->where('project_id', $data['project_id']);
        }

        if (! empty($data['environment_id'])) {
            $query->where('environment_id', $data['environment_id']);
        }

        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }

        if (! empty($data['search'])) {
            $search = $data['search'];
            $query->where(function ($builder) use ($search): void {
                $builder->where('name', 'like', '%'.$search.'%')
                    ->orWhere('management_url', 'like', '%'.$search.'%');
            });
        }

        $limit = (int) ($data['per_page'] ?? 50);
        $connections = $query->orderByDesc('id')->limit($limit)->get();

        return GatewayConnectionResource::collection($connections)->response();
    }

    public function store(GatewayConnectionRequest $request): JsonResponse
    {
        $data = $request->validated();
        $project = Project::findOrFail($data['project_id']);
        $this->authorizeProjectAccess($request, $project);

        $apiKey = (string) $data['api_key'];
        unset($data['api_key']);

        $connection = GatewayConnection::create([
            'project_id' => $project->id,
            'environment_id' => $data['environment_id'] ?? null,
            'type' => $data['type'] ?? 'apisix',
            'name' => $data['name'],
            'management_url' => $data['management_url'],
            'auth_type' => $data['auth_type'] ?? 'api_key',
            'credentials' => ['api_key' => $apiKey],
            'key_hint' => Str::substr($apiKey, -4),
            'status' => 'pending',
            'settings' => $data['settings'] ?? null,
        ]);

        $connection->load(['project:id,name', 'environment:id,name'])->loadCount('discoveredApis');

        $this->audit->record('gateway_connection.created', $connection, [], [
            'project_id' => $connection->project_id,
            'name' => $connection->name,
            'type' => $connection->type,
            'management_url' => $connection->management_url,
            'key_hint' => $connection->key_hint,
        ]);

        return (new GatewayConnectionResource($connection))->response()->setStatusCode(201);
    }

    public function show(Request $request, GatewayConnection $connection): JsonResponse
    {
        $this->authorizeConnectionAccess($request, $connection);
        $connection->load(['project:id,name', 'environment:id,name'])->loadCount('discoveredApis');

        return (new GatewayConnectionResource($connection))->response();
    }

    public function update(GatewayConnectionRequest $request, GatewayConnection $connection): JsonResponse
    {
        $this->authorizeConnectionAccess($request, $connection);

        $data = $request->validated();
        $oldProjectId = $connection->project_id;
        $projectId = (int) ($data['project_id'] ?? $oldProjectId);
        $project = Project::findOrFail($projectId);
        $this->authorizeProjectAccess($request, $project);
        $data['project_id'] = $projectId;

        if ($projectId !== (int) $oldProjectId && ! array_key_exists('environment_id', $data)) {
            $data['environment_id'] = null;
        }

        $apiKey = isset($data['api_key']) ? (string) $data['api_key'] : null;
        unset($data['api_key']);

        $before = $connection->only([
            'project_id',
            'environment_id',
            'name',
            'type',
            'management_url',
            'auth_type',
            'key_hint',
            'status',
            'settings',
        ]);

        if ($apiKey !== null && $apiKey !== '') {
            $credentials = $connection->credentials;
            $credentials = is_array($credentials) ? $credentials : [];
            $credentials['api_key'] = $apiKey;

            $data['credentials'] = $credentials;
            $data['key_hint'] = Str::substr($apiKey, -4);
        }

        $connection->update($data);
        $connection->load(['project:id,name', 'environment:id,name'])->loadCount('discoveredApis');

        $this->audit->record('gateway_connection.updated', $connection, $before, $connection->only([
            'project_id',
            'environment_id',
            'name',
            'type',
            'management_url',
            'auth_type',
            'key_hint',
            'status',
            'settings',
        ]));

        return (new GatewayConnectionResource($connection))->response();
    }

    public function destroy(Request $request, GatewayConnection $connection): JsonResponse
    {
        $this->authorizeConnectionAccess($request, $connection);

        $this->audit->record('gateway_connection.deleted', $connection, $connection->only([
            'project_id',
            'name',
            'type',
            'management_url',
            'key_hint',
        ]), []);

        $connection->delete();

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, GatewayConnection $connection): JsonResponse
    {
        $this->authorizeConnectionAccess($request, $connection);

        $started = hrtime(true);

        try {
            $result = $this->adapters->forConnection($connection)->testConnection($connection);
            $connection->update(['status' => 'active', 'last_error' => null]);
        } catch (GatewayException $exception) {
            $message = $this->redaction->sanitizeMessage(
                $exception->getMessage(),
                $this->secrets($connection)
            );

            $connection->update(['status' => 'error', 'last_error' => $message]);

            $result = [
                'status' => 'error',
                'message' => $message,
                'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            ];
        }

        $this->audit->record('gateway_connection.tested', $connection, [], [
            'status' => $result['status'],
            'latency_ms' => $result['latency_ms'],
        ]);

        return response()->json($result);
    }

    public function sync(Request $request, GatewayConnection $connection): JsonResponse
    {
        $this->authorizeConnectionAccess($request, $connection);

        $run = $this->discovery->createSyncRun($connection, $request->user()->id);
        SyncGatewayConnectionJob::dispatch($run->id);

        $this->audit->record('gateway_connection.sync_requested', $connection, [], [
            'sync_run_id' => $run->id,
            'status' => $run->status,
        ]);

        return response()->json([
            'sync_run_id' => $run->id,
            'status' => $run->status,
        ], 202);
    }

    public function syncRuns(Request $request, GatewayConnection $connection): JsonResponse
    {
        $this->authorizeConnectionAccess($request, $connection);

        $runs = $connection->syncRuns()->latest()->limit(50)->get();

        return DiscoverySyncRunResource::collection($runs)->response();
    }

    /**
     * @return array<int, string>
     */
    private function secrets(GatewayConnection $connection): array
    {
        try {
            $credentials = $connection->credentials;
        } catch (Throwable) {
            return [];
        }

        if (! is_array($credentials)) {
            return [];
        }

        return array_values(array_filter(
            $credentials,
            static fn ($value) => is_string($value) && strlen($value) >= 4
        ));
    }
}
