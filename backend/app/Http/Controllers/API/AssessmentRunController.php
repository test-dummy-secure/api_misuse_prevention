<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssessmentRunRequest;
use App\Models\AssessmentCredential;
use App\Models\AssessmentRun;
use App\Models\DiscoveredApi;
use App\Models\Environment;
use App\Models\Project;
use App\Services\Assessment\AssessmentOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AssessmentRunController extends Controller
{
    use EnsuresOwnership;

    public function __construct(private readonly AssessmentOrchestrator $orchestrator)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $projectIds = Project::query()->where('owner_id', $request->user()->id)->pluck('id');
        $runs = AssessmentRun::query()
            ->whereIn('project_id', $projectIds)
            ->with(['project:id,name', 'environment:id,name,slug,base_url', 'items.discoveredApi:id,name,path,methods,status'])
            ->withCount(['items', 'results'])
            ->latest()
            ->paginate((int) $request->integer('per_page', 25));

        return response()->json($runs);
    }

    public function store(AssessmentRunRequest $request): JsonResponse
    {
        $data = $request->validated();
        $project = Project::findOrFail($data['project_id']);
        $this->authorizeProjectAccess($request, $project);

        if (! empty($data['environment_id'])) {
            $environment = Environment::findOrFail($data['environment_id']);
            if ((int) $environment->project_id !== (int) $project->id) {
                throw ValidationException::withMessages(['environment_id' => 'The environment does not belong to the selected project.']);
            }
        }

        if (! empty($data['assessment_credential_id'])) {
            $credential = AssessmentCredential::findOrFail($data['assessment_credential_id']);
            if ((int) $credential->project_id !== (int) $project->id) {
                throw ValidationException::withMessages(['assessment_credential_id' => 'The credential does not belong to the selected project.']);
            }
        }

        $apiIds = array_values(array_unique($data['api_ids']));
        $validCount = DiscoveredApi::query()
            ->where('project_id', $project->id)
            ->whereIn('id', $apiIds)
            ->where('status', '!=', 'removed_from_gateway')
            ->count();

        if ($validCount !== count($apiIds)) {
            throw ValidationException::withMessages([
                'api_ids' => 'Every selected API must belong to the project and remain discoverable.',
            ]);
        }

        $run = $this->orchestrator->create($data, $request->user()->id);
        return response()->json($this->runPayload($run), 201);
    }

    public function show(Request $request, AssessmentRun $assessmentRun): JsonResponse
    {
        $this->authorizeProjectAccess($request, $assessmentRun->project);
        return response()->json($this->runPayload($assessmentRun));
    }

    public function start(Request $request, AssessmentRun $assessmentRun): JsonResponse
    {
        $this->authorizeProjectAccess($request, $assessmentRun->project);
        $run = $this->orchestrator->start($assessmentRun, $request->user()->id);
        return response()->json($this->runPayload($run));
    }

    public function cancel(Request $request, AssessmentRun $assessmentRun): JsonResponse
    {
        $this->authorizeProjectAccess($request, $assessmentRun->project);
        $run = $this->orchestrator->cancel($assessmentRun, $request->user()->id);
        return response()->json($this->runPayload($run));
    }

    public function retry(Request $request, AssessmentRun $assessmentRun): JsonResponse
    {
        $this->authorizeProjectAccess($request, $assessmentRun->project);
        $run = $this->orchestrator->retry($assessmentRun, $request->user()->id);
        return response()->json($this->runPayload($run));
    }

    private function runPayload(AssessmentRun $run): array
    {
        $run->load([
            'project:id,name',
            'environment:id,name,slug,base_url',
            'credential:id,project_id,name,auth_type,header_name,secret_hint',
            'items.discoveredApi:id,name,path,methods,status',
            'items.results.testDefinition:id,key,name,category,owasp_refs,severity_default',
        ]);

        return [
            'id' => $run->id,
            'project' => $run->project,
            'environment' => $run->environment,
            'credential' => $run->credential,
            'assessment_credential_id' => $run->assessment_credential_id,
            'status' => $run->status,
            'mode' => $run->mode,
            'scope' => $run->scope,
            'approved_at' => $run->approved_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'error_message' => $run->error_message,
            'items' => $run->items,
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}
