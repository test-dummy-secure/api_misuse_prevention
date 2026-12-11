<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\EnsuresOwnership;
use App\Http\Controllers\Controller;
use App\Models\AssessmentRun;
use App\Models\Project;
use App\Models\ProjectReport;
use App\Models\SecurityFinding;
use App\Services\Analysis\CoverageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectReportController extends Controller
{
    use EnsuresOwnership;

    public function __construct(private readonly CoverageService $coverage)
    {
    }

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
        $findingsCompact = $findings->map(function ($f) {
            return [
                'id' => $f->id,
                'assessment_result_id' => $f->assessment_result_id,
                'title' => $f->title,
                'severity' => $f->severity,
                'classification' => $f->classification,
                'status' => $f->status,
                'api' => $f->discoveredApi?->path ?? $f->discoveredApi?->name,
                'description' => $f->description,
                'impact' => $f->impact,
                'recommendation' => $f->recommendation,
                'test_key' => $f->assessmentResult?->testDefinition?->key,
                'test_name' => $f->assessmentResult?->testDefinition?->name,
                'engine' => str_starts_with((string) ($f->assessmentResult?->testDefinition?->key ?? ''), 'zap.') ? 'zap' : 'custom',
            ];
        })->values()->all();
        $completed = 0;
        $applicable = 0;
        $resultDetails = [];
        if ($run) {
            $results = $run->results()->with(['testDefinition:id,key,name,category', 'apiItem.discoveredApi:id,name,path,methods'])->get();
            $applicable = $results->count();
            $completed = $results->whereIn('status', ['Passed', 'Failed'])->count();
            $resultDetails = $results->map(function ($result) {
                $evidence = data_get($result->raw_result, 'evidence', []);
                if (!is_array($evidence)) $evidence = [];
                return [
                    'id' => $result->id,
                    'test_key' => $result->testDefinition?->key,
                    'test_name' => $result->testDefinition?->name,
                    'api' => $result->apiItem?->discoveredApi?->path ?? $result->apiItem?->discoveredApi?->name,
                    'status' => $result->status,
                    'severity' => $result->severity,
                    'classification' => $result->finding_classification,
                    'summary' => $result->summary,
                    'impact' => $result->impact,
                    'recommendation' => $result->recommendation,
                    'reason' => data_get($result->raw_result, 'reason'),
                    'evidence_count' => count($evidence),
                    'evidence' => $evidence,
                    'engine' => str_starts_with((string) ($result->testDefinition?->key ?? ''), 'zap.') ? 'zap' : 'custom',
                    'executed_at' => optional($result->executed_at)?->toIso8601String(),
                ];
            })->all();
        }

        $customResults = array_values(array_filter($resultDetails, fn ($r) => ($r['engine'] ?? 'custom') === 'custom' && !in_array($r['test_key'] ?? '', ['zap.passive_scan','zap.active_scan'], true)));
        $zapPassiveResults = array_values(array_filter($resultDetails, fn ($r) => ($r['test_key'] ?? '') === 'zap.passive_scan'));
        $zapActiveResults = array_values(array_filter($resultDetails, fn ($r) => ($r['test_key'] ?? '') === 'zap.active_scan'));
        $zapResults = array_merge($zapPassiveResults, $zapActiveResults);

        $slimResult = function (array $r): array {
            return [
                'id' => $r['id'] ?? null,
                'test_key' => $r['test_key'] ?? null,
                'test_name' => $r['test_name'] ?? null,
                'api' => $r['api'] ?? null,
                'status' => $r['status'] ?? null,
                'severity' => $r['severity'] ?? null,
                'classification' => $r['classification'] ?? null,
                'summary' => $r['summary'] ?? null,
                'reason' => $r['reason'] ?? null,
                'evidence_count' => $r['evidence_count'] ?? 0,
                'executed_at' => $r['executed_at'] ?? null,
            ];
        };

        $zapDeduped = [];
        foreach ($zapResults as $zr) {
            $scanLabel = ($zr['test_key'] ?? '') === 'zap.active_scan' ? 'ZAP Active Scan' : 'ZAP Passive Scan';
            $scanKind = ($zr['test_key'] ?? '') === 'zap.active_scan' ? 'active' : 'passive';
            $evidence = $zr['evidence'] ?? [];
            if (!is_array($evidence) || $evidence === []) {
                $evidence = [[
                    'type' => 'zap_summary',
                    'assertions' => [['name' => $zr['test_name'] ?? $zr['test_key'] ?? 'ZAP Alert', 'pluginId' => $zr['test_key'] ?? 'zap', 'risk' => $zr['severity'] ?? 'Informational', 'confidence' => '']],
                    'metadata' => [],
                    'request_redacted' => ['method' => 'GET', 'url' => $zr['api'] ?? ''],
                    'response_redacted' => [],
                ]];
            }
            foreach ($evidence as $ev) {
                $assertion = is_array($ev['assertions'][0] ?? null) ? $ev['assertions'][0] : [];
                $plugin = (string) ($assertion['pluginId'] ?? data_get($ev, 'metadata.pluginId', $zr['test_key'] ?? 'zap'));
                $name = (string) ($assertion['name'] ?? $zr['test_name'] ?? 'ZAP Alert');
                $risk = (string) ($assertion['risk'] ?? $zr['severity'] ?? 'Informational');
                $confidence = (string) ($assertion['confidence'] ?? '');
                $url = (string) (data_get($ev, 'request_redacted.url') ?? $zr['api'] ?? '');
                $key = strtolower($plugin.'|'.$name.'|'.$url);
                if (!isset($zapDeduped[$key])) {
                    $zapDeduped[$key] = [
                        'plugin_id' => $plugin,
                        'name' => $name,
                        'risk' => $risk,
                        'confidence' => $confidence,
                        'url' => $url,
                        'detected_by' => [],
                        'scan_types' => [],
                        'evidence' => $ev,
                    ];
                }
                if (!in_array($scanLabel, $zapDeduped[$key]['detected_by'], true)) {
                    $zapDeduped[$key]['detected_by'][] = $scanLabel;
                }
                if (!in_array($scanKind, $zapDeduped[$key]['scan_types'], true)) {
                    $zapDeduped[$key]['scan_types'][] = $scanKind;
                }
            }
        }

        $zapDeduped = array_values(array_map(function ($f) {
            $types = $f['scan_types'];
            $f['source'] = count($types) > 1 ? 'Common (ZAP Passive + ZAP Active)' : (($types[0] ?? 'passive') === 'active' ? 'ZAP Active only' : 'ZAP Passive only');
            unset($f['scan_types']);
            return $f;
        }, $zapDeduped));

        $zapCommon = array_values(array_filter($zapDeduped, fn ($f) => str_starts_with((string) $f['source'], 'Common')));
        $zapActiveOnly = array_values(array_filter($zapDeduped, fn ($f) => ($f['source'] ?? '') === 'ZAP Active only'));
        $zapPassiveOnly = array_values(array_filter($zapDeduped, fn ($f) => ($f['source'] ?? '') === 'ZAP Passive only'));

        $customFindings = $findings
            ->filter(fn ($f) => !str_starts_with((string) ($f->assessmentResult?->testDefinition?->key ?? ''), 'zap.'))
            ->map(function ($f) {
                $ev = $f->assessmentResult?->evidence?->map(fn ($e) => [
                    'type' => $e->type,
                    'request_redacted' => $e->redacted_request,
                    'response_redacted' => $e->redacted_response,
                    'metadata' => $e->metadata,
                ])->values()->all() ?? [];
                return [
                    'id' => $f->id,
                    'title' => $f->title,
                    'severity' => $f->severity,
                    'classification' => $f->classification,
                    'status' => $f->status,
                    'api' => $f->discoveredApi?->path ?? $f->discoveredApi?->name,
                    'description' => $f->description,
                    'impact' => $f->impact,
                    'recommendation' => $f->recommendation,
                    'evidence' => $ev,
                ];
            })->values();

        $zapFindingSlim = fn (array $f): array => [
            'plugin_id' => $f['plugin_id'],
            'name' => $f['name'],
            'risk' => $f['risk'],
            'confidence' => $f['confidence'],
            'url' => $f['url'],
            'detected_by' => $f['detected_by'],
            'source' => $f['source'],
        ];
        $zapFindingEvidence = fn (array $f): array => [
            'plugin_id' => $f['plugin_id'],
            'name' => $f['name'],
            'url' => $f['url'],
            'detected_by' => $f['detected_by'],
            'evidence' => $f['evidence'],
        ];

        $hasCustom = count($customResults) > 0 || (($run?->scope['engine'] ?? null) === 'custom');
        $hasZapPassive = count($zapPassiveResults) > 0;
        $hasZapActive = count($zapActiveResults) > 0;
        $hasZap = $hasZapPassive || $hasZapActive;

        $grouped = [];

        if ($hasCustom) {
            $grouped['custom_security_scan'] = [
                'label' => 'Custom security scan',
                'report' => [
                    'results' => array_map($slimResult, $customResults),
                ],
                'findings' => $customFindings->map(fn ($f) => collect($f)->except('evidence')->all())->values(),
                'evidence' => $customFindings->map(fn ($f) => [
                    'finding_id' => $f['id'],
                    'title' => $f['title'],
                    'api' => $f['api'],
                    'evidence' => $f['evidence'],
                ])->values(),
            ];
        }

        if ($hasZapPassive && $hasZapActive) {
            $grouped['zap_common'] = [
                'label' => 'Common (ZAP Passive + ZAP Active)',
                'report' => [
                    'passive_scan' => array_map($slimResult, $zapPassiveResults),
                    'active_scan' => array_map($slimResult, $zapActiveResults),
                    'note' => 'Active scan traffic is also analyzed by passive rules, so common header/config findings may appear in both scans. Common findings are shown once below (not duplicated per scan).',
                ],
                'findings' => array_map($zapFindingSlim, $zapCommon),
                'evidence' => array_map($zapFindingEvidence, $zapCommon),
            ];
            $grouped['zap_active_only'] = [
                'label' => 'ZAP Active Scan (only)',
                'report' => [
                    'note' => 'Only findings detected by ZAP Active scan and NOT present in common findings are listed here.',
                    'unique_finding_count' => count($zapActiveOnly),
                ],
                'findings' => array_map($zapFindingSlim, $zapActiveOnly),
                'evidence' => array_map($zapFindingEvidence, $zapActiveOnly),
            ];
            $grouped['zap_passive_only'] = [
                'label' => 'ZAP Passive Scan (only)',
                'report' => [
                    'note' => 'Only findings detected by ZAP Passive scan and NOT present in common findings are listed here.',
                    'unique_finding_count' => count($zapPassiveOnly),
                ],
                'findings' => array_map($zapFindingSlim, $zapPassiveOnly),
                'evidence' => array_map($zapFindingEvidence, $zapPassiveOnly),
            ];
        } elseif ($hasZapPassive) {
            $grouped['zap_passive_scan'] = [
                'label' => 'ZAP Passive Scan',
                'report' => [
                    'results' => array_map($slimResult, $zapPassiveResults),
                ],
                'findings' => array_map($zapFindingSlim, $zapDeduped),
                'evidence' => array_map($zapFindingEvidence, $zapDeduped),
            ];
        } elseif ($hasZapActive) {
            $grouped['zap_active_scan'] = [
                'label' => 'ZAP Active Scan',
                'report' => [
                    'results' => array_map($slimResult, $zapActiveResults),
                ],
                'findings' => array_map($zapFindingSlim, $zapDeduped),
                'evidence' => array_map($zapFindingEvidence, $zapDeduped),
            ];
        }

        // Fallback: if nothing was detected (e.g. empty run), keep a single section.
        if ($grouped === [] && $resultDetails !== []) {
            $grouped['assessment_results'] = [
                'label' => 'Assessment results',
                'report' => ['results' => array_map($slimResult, $resultDetails)],
                'findings' => $findingsCompact,
                'evidence' => [],
            ];
        }

        $assessmentResultsCompact = array_map($slimResult, $resultDetails);

        return [
            'executive_summary' => [
                'project' => $project->name,
                'assessment_run_id' => $run?->id,
                'engine' => $run?->scope['engine'] ?? null,
                'mode' => $run?->mode ?? ($run?->scope['mode'] ?? null),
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
                'tests_not_counted_as_passed' => ['Blocked', 'Inconclusive', 'Not Tested', 'Not Applicable'],
            ],
            'coverage_ledger' => $this->coverage->forProject($project),
            'sections' => $grouped,
            'assessment_results' => $assessmentResultsCompact,
            'severity_distribution' => $severity,
            'verified_vulnerabilities' => array_values(array_filter($findingsCompact, fn ($f) => ($f['classification'] ?? '') === 'Verified Vulnerability')),
            'potential_vulnerabilities' => array_values(array_filter($findingsCompact, fn ($f) => ($f['classification'] ?? '') === 'Potential Vulnerability')),
            'findings' => $findingsCompact,
            'limitations' => [
                'Discovery is gateway-driven: only APIs registered in the gateway management plane are inventoried.',
                'Assessments are out-of-band: this platform does not sit in the request path and cannot block live traffic.',
                'Passive mode performs gateway configuration review only and sends no requests to the target API.',
                'Findings are derived only from completed assessment records.',
                'Blocked, inconclusive and untested checks do not count as passed.',
                'Reports do not provide an assurance claim for areas outside the assessment scope.',
                $run ? 'Discovered API inventory is scoped to APIs selected in the assessment run when available.' : 'No assessment run selected; inventory shows project APIs.',
                'When engine is "all", use the "sections" field for report grouped by Custom / ZAP Active / ZAP Passive.',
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
                $finding['test_key'] ?? '',
                $finding['title'] ?? '',
                $finding['severity'] ?? '',
                $finding['classification'] ?? '',
                $finding['status'] ?? '',
                $finding['api'] ?? '',
                $finding['description'] ?? '',
            ]);
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        return $contents;
    }
}
