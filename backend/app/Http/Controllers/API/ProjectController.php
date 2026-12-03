<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProjectController extends Controller
{
    use EnsuresOwnership;

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $projects = Project::query()
            ->where('owner_id', $request->user()->id)
            ->withCount(['environments', 'gatewayConnections', 'discoveredApis'])
            ->orderByDesc('id')
            ->get();

        return ProjectResource::collection($projects)->response();
    }

    public function store(ProjectRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['owner_id'] = $request->user()->id;
        $data['slug'] = $this->uniqueSlug($data['name']);
        $data['status'] = $data['status'] ?? 'active';

        $project = Project::create($data);
        $project->loadCount(['environments', 'gatewayConnections', 'discoveredApis']);

        $this->audit->record('project.created', $project, [], [
            'name' => $project->name,
            'status' => $project->status,
        ]);

        return (new ProjectResource($project))->response()->setStatusCode(201);
    }

    public function show(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectAccess($request, $project);
        $project->loadCount(['environments', 'gatewayConnections', 'discoveredApis']);

        return (new ProjectResource($project))->response();
    }

    public function update(ProjectRequest $request, Project $project): JsonResponse
    {
        $this->authorizeProjectAccess($request, $project);

        $before = $project->only(['name', 'description', 'status']);
        $project->update($request->validated());
        $project->loadCount(['environments', 'gatewayConnections', 'discoveredApis']);

        $this->audit->record('project.updated', $project, $before, $project->only([
            'name',
            'description',
            'status',
        ]));

        return (new ProjectResource($project))->response();
    }

    public function destroy(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectAccess($request, $project);

        $this->audit->record('project.deleted', $project, $project->only(['name', 'slug', 'status']), []);
        $project->delete();

        return response()->json(['ok' => true]);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? $base : 'project';
        $slug = $base;
        $suffix = 2;

        while (Project::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
