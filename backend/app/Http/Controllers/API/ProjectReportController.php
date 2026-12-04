<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Models\AssessmentRun;
use App\Models\Project;
use App\Models\ProjectReport;
use App\Models\SecurityFinding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectReportController extends Controller
{
    use EnsuresOwnership;

    public function generate(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectAccess($request, $project);
        $validated = $request->validate([
            'assessment_run_id' => ['nullable', 'integer', 'exists:assessment_runs,id'],
            'format' => ['required', 'in:json,csv'],
        ]);

        $run = null;
        if (! empty($validated['assessment_run_id'])) {
            $run = AssessmentRun::where('project_id', $project->id)
                ->findOrFail($validated['assessment_run_id']);
        }

        $payload = $this->buildPayload($project, $run);
        $format = $validated['format'];
        $filename = 'project-'.$project->id.'-'.now()->format('YmdHis').'.'.$format;
        $path = 'reports/'.$filename;

        if ($format === 'json') {
            Storage::disk('public')->put($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            Storage::disk('public')->put($path, $this->csv($payload));
        }

        $report = ProjectReport::create([
            'project_id' => $project->id,
            'assessment_run_id' => $run?->id,
            'format' => $format,
            'path' => $path,
            'generated_by' => $request->user()->id,
            'generated_at' => now(),
        ]);

        return response()->json([
            'id' => $report->id,
            'format' => $report->format,
            'download_url' => '/api/reports/'.$report->id.'/download',
            'generated_at' => $report->generated_at->toIso8601String(),
        ], 201);
    }

    public function download(Request $request, ProjectReport $report): StreamedResponse|Response
    {
        $this->authorizeProjectAccess($request, $report->project);
        if (! Storage::disk('public')->exists($report->path)) {
            abort(404, 'The report file is no longer available.');
        }

        $filename = basename($report->path);
        $mime = $report->format === 'csv' ? 'text/csv' : 'application/json';
        return Storage::disk('public')->download($report->path, $filename, [
            'Content-Type' => $mime,
        ]);
    }

    private function buildPayload(Project $project, ?AssessmentRun $run): array
    {
        $allApis = $project->discoveredApis()
            ->with(['categoryMappings.category', 'gatewayConnection:id,name,type,management_url'])
            ->get();

        $assessedApiIds = $run
            ? $run->items()->pluck('discovered_api_id')->filter()->unique()->values()
            : collect();
        $apis = $run && $assessedApiIds->isNotEmpty()
            ? $allApis->whereIn('id', $assessedApiIds)->values()
            : $allApis;

        $findingQuery = SecurityFinding::query()
            ->whereIn('discovered_api_id', $apis->pluck('id'))
            ->with(['discoveredApi:id,name,path', 'assessmentResult.testDefinition:id,key,name,category']);
        if ($run) {
            $findingQuery->whereHas('assessmentResult', fn ($query) => $query->where('assessment_run_id', $run->id));
        }
        $findings = $findingQuery->get();

        $severity = $findings->countBy('severity')->sortKeys()->all();
        $completed = 0;
        $applicable = 0;
        $resultDetails = [];
        if ($run) {
            $results = $run->results()->with(['testDefinition:id,key,name,category', 'assessmentApiItem.discoveredApi:id,name,path,methods'])->get();
            $applicable = $results->count();
            $completed = $results->whereIn('status', ['Passed', 'Failed'])->count();
            $resultDetails = $results->map(fn ($result) => [
                'id' => $result->id,
                'test_key' => $result->testDefinition?->key,
                'test_name' => $result->testDefinition?->name,
                'api' => $result->assessmentApiItem?->discoveredApi?->path,
                'status' => $result->status,
                'severity' => $result->severity,
                'classification' => $result->finding_classification,
                'summary' => $result->summary,
                'impact' => $result->impact,
                'recommendation' => $result->recommendation,
                'executed_at' => $result->executed_at?->toIso8601String(),
            ])->values()->all();
        }

        return [
            'executive_summary' => [
                'project' => $project->name,
                'assessment_run_id' => $run?->id,
                'engine' => $run?->scope['engine'] ?? null,
                'discovered_api_count' => $apis->count(),
                'project_api_count' => $allApis->count(),
                'finding_count' => $findings->count(),
                'critical_high_findings' => $findings->whereIn('severity', ['Critical', 'High'])->count(),
            ],
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'description' => $project->description,
                'status' => $project->status,
            ],
            'gateway_information' => $project->gatewayConnections()->get(['id', 'name', 'type', 'status', 'last_sync_at'])->toArray(),
            'discovery_summary' => [
                'active' => $apis->where('status', 'active')->count(),
                'disabled' => $apis->where('status', 'disabled')->count(),
                'removed' => $apis->where('removed_from_gateway', true)->count(),
            ],
            'discovered_api_inventory' => $apis->map(fn ($api) => [
                'id' => $api->id,
                'name' => $api->name,
                'path' => $api->path,
                'methods' => $api->methods,
                'status' => $api->status,
                'exposure' => $api->exposure,
                'categories' => $api->categoryMappings->map(fn ($mapping) => $mapping->category?->name)->filter()->values(),
            ]),
            'assessment_coverage' => [
                'completed_applicable_checks' => $completed,
                'total_applicable_checks' => $applicable,
                'percentage' => $applicable > 0 ? round(($completed / $applicable) * 100, 2) : 0,
            ],
            'assessment_results' => $resultDetails,
            'severity_distribution' => $severity,
            'verified_vulnerabilities' => $findings->where('classification', 'Verified Vulnerability')->values(),
            'potential_vulnerabilities' => $findings->where('classification', 'Potential Vulnerability')->values(),
            'findings' => $findings,
            'assessment_history' => $project->assessmentRuns()->latest()->limit(25)->get([
                'id', 'status', 'started_at', 'completed_at', 'created_at',
            ]),
            'limitations' => [
                'Findings are derived only from completed assessment records.',
                'Blocked, inconclusive and untested checks do not count as passed.',
                'Reports do not provide an assurance claim for areas outside the assessment scope.',
                $run ? 'Discovered API inventory is scoped to APIs selected in the assessment run when available.' : 'No assessment run selected; inventory shows project APIs.',
            ],
        ];
    }

    private function csv(array $payload): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['Section', 'Type', 'Name', 'Severity', 'Classification', 'Status', 'Path', 'Description']);

        foreach ($payload['assessment_results'] ?? [] as $result) {
            fputcsv($stream, [
                'Assessment Result',
                $result['test_key'] ?? '',
                $result['test_name'] ?? '',
                $result['severity'] ?? '',
                $result['classification'] ?? '',
                $result['status'] ?? '',
                $result['api'] ?? '',
                $result['summary'] ?? '',
            ]);
        }

        foreach ($payload['findings'] as $finding) {
            fputcsv($stream, [
                'Finding',
                $finding->assessmentResult?->testDefinition?->category,
                $finding->title,
                $finding->severity,
                $finding->classification,
                $finding->status,
                $finding->discoveredApi?->path,
                $finding->description,
            ]);
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        return $contents;
    }
}
