<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\SecurityFinding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SecurityFindingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $projectIds = Project::query()->where('owner_id', $request->user()->id)->pluck('id');
        $query = SecurityFinding::query()
            ->whereHas('discoveredApi', fn ($builder) => $builder->whereIn('project_id', $projectIds))
            ->with(['discoveredApi:id,name,path', 'assessmentResult.testDefinition:id,key,name,category']);

        if ($request->filled('severity')) {
            $query->where('severity', $request->string('severity'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return response()->json($query->latest()->paginate((int) $request->integer('per_page', 25)));
    }

    public function updateStatus(Request $request, SecurityFinding $finding): JsonResponse
    {
        $project = $finding->discoveredApi->project;
        if (! $project || (int) $project->owner_id !== (int) $request->user()->id) {
            abort(403, 'You do not own this finding.');
        }

        $validated = $request->validate([
            'status' => ['required', 'in:open,accepted,resolved,false_positive'],
        ]);
        $finding->update($validated);

        return response()->json($finding->fresh());
    }
}
