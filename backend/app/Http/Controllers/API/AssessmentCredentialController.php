<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssessmentCredentialRequest;
use App\Http\Resources\AssessmentCredentialResource;
use App\Models\AssessmentCredential;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AssessmentCredentialController extends Controller
{
    use EnsuresOwnership;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
        ]);

        $project = Project::findOrFail($data['project_id']);
        $this->authorizeProjectAccess($request, $project);

        $credentials = AssessmentCredential::query()
            ->where('project_id', $project->id)
            ->with(['environment:id,name'])
            ->orderByDesc('id')
            ->get();

        return AssessmentCredentialResource::collection($credentials)->response();
    }

    public function store(AssessmentCredentialRequest $request): JsonResponse
    {
        $data = $request->validated();
        $project = Project::findOrFail($data['project_id']);
        $this->authorizeProjectAccess($request, $project);

        $secret = (string) $data['secret'];
        $credential = AssessmentCredential::create([
            'project_id' => $project->id,
            'environment_id' => $data['environment_id'] ?? null,
            'created_by' => $request->user()?->id,
            'name' => $data['name'],
            'auth_type' => $data['auth_type'],
            'header_name' => $this->normalizeHeaderName($data['auth_type'], $data['header_name'] ?? null),
            'secret' => $secret,
            'secret_hint' => Str::substr($secret, -4),
            'description' => $data['description'] ?? null,
            'meta' => $data['meta'] ?? null,
        ]);

        return (new AssessmentCredentialResource($credential->load('environment:id,name')))
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(Request $request, AssessmentCredential $credential): JsonResponse
    {
        $project = Project::findOrFail($credential->project_id);
        $this->authorizeProjectAccess($request, $project);

        $credential->delete();

        return response()->json(['ok' => true]);
    }

    private function normalizeHeaderName(string $authType, ?string $headerName): ?string
    {
        $headerName = is_string($headerName) ? trim($headerName) : '';

        return match ($authType) {
            'bearer' => 'Authorization',
            'api_key_header' => $headerName !== '' ? $headerName : 'x-api-key',
            'custom_header' => $headerName !== '' ? $headerName : null,
            'basic' => 'Authorization',
            default => $headerName !== '' ? $headerName : null,
        };
    }
}
