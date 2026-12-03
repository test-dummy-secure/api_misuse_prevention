<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Http\Requests\EnvironmentRequest;
use App\Http\Resources\EnvironmentResource;
use App\Models\Environment;
use App\Models\Project;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EnvironmentController extends Controller
{
    use EnsuresOwnership;

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectAccess($request, $project);

        $environments = $project->environments()
            ->withCount(['gatewayConnections', 'discoveredApis'])
            ->orderBy('name')
            ->get();

        return EnvironmentResource::collection($environments)->response();
    }

    public function store(EnvironmentRequest $request, Project $project): JsonResponse
    {
        $this->authorizeProjectAccess($request, $project);

        $data = $request->validated();
        $data['project_id'] = $project->id;
        $data['slug'] = $this->uniqueSlug($project->id, $data['name']);
        $data['approval_status'] = $data['approval_status'] ?? 'pending';
        $data['allow_active_testing'] = $data['allow_active_testing'] ?? false;
        $data['risk_level'] = $data['risk_level'] ?? 'unknown';

        $environment = Environment::create($data);
        $environment->loadCount(['gatewayConnections', 'discoveredApis']);

        $this->audit->record('environment.created', $environment, [], [
            'project_id' => $project->id,
            'name' => $environment->name,
            'approval_status' => $environment->approval_status,
        ]);

        return (new EnvironmentResource($environment))->response()->setStatusCode(201);
    }

    public function show(Request $request, Environment $environment): JsonResponse
    {
        $this->authorizeEnvironmentAccess($request, $environment);
        $environment->loadCount(['gatewayConnections', 'discoveredApis']);

        return (new EnvironmentResource($environment))->response();
    }

    public function update(EnvironmentRequest $request, Environment $environment): JsonResponse
    {
        $this->authorizeEnvironmentAccess($request, $environment);

        $before = $environment->only([
            'name',
            'base_url',
            'description',
            'approval_status',
            'allow_active_testing',
            'risk_level',
        ]);

        $environment->update($request->validated());
        $environment->loadCount(['gatewayConnections', 'discoveredApis']);

        $this->audit->record('environment.updated', $environment, $before, $environment->only([
            'name',
            'base_url',
            'description',
            'approval_status',
            'allow_active_testing',
            'risk_level',
        ]));

        return (new EnvironmentResource($environment))->response();
    }

    public function destroy(Request $request, Environment $environment): JsonResponse
    {
        $this->authorizeEnvironmentAccess($request, $environment);

        $this->audit->record('environment.deleted', $environment, $environment->only(['name', 'slug']), []);
        $environment->delete();

        return response()->json(['ok' => true]);
    }

    private function uniqueSlug(int $projectId, string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? $base : 'environment';
        $slug = $base;
        $suffix = 2;

        while (Environment::where('project_id', $projectId)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
