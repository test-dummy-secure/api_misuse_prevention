<?php

namespace App\Services\Analysis;

use App\Models\AssessmentResult;
use App\Models\DiscoveredApi;
use App\Models\Project;
use App\Models\SecurityFinding;

class CoverageService
{
    private const FINDING_WEIGHTS = [
        'critical' => 40,
        'high' => 25,
        'medium' => 12,
        'low' => 5,
        'informational' => 1,
    ];

    private const RISK_ORDER = [
        'unknown' => 0,
        'low' => 1,
        'medium' => 2,
        'high' => 3,
        'critical' => 4,
    ];

    /**
     * Build a per-API coverage and risk ledger for a project.
     *
     * This is additive reporting: it reads existing discovery, assessment and
     * finding records and does not alter assessment execution.
     */
    public function forProject(Project $project): array
    {
        $apis = $project->discoveredApis()
            ->orderBy('path')
            ->get();

        $apiIds = $apis->pluck('id')->all();

        $results = AssessmentResult::query()
            ->whereHas('assessmentRun', function ($query) use ($project): void {
                $query->where('project_id', $project->id);
            })
            ->with('apiItem:id,assessment_run_id,discovered_api_id')
            ->orderByDesc('executed_at')
            ->orderByDesc('id')
            ->get([
                'id',
                'assessment_run_id',
                'assessment_api_item_id',
                'security_test_definition_id',
                'status',
                'severity',
                'finding_classification',
                'executed_at',
            ]);

        $findings = SecurityFinding::query()
            ->whereIn('discovered_api_id', $apiIds)
            ->where('status', 'open')
            ->get(['id', 'discovered_api_id', 'severity', 'status']);

        // Latest terminal result per (api, test definition).
        $latestByApi = [];
        $seen = [];
        foreach ($results as $result) {
            $apiId = $result->apiItem?->discovered_api_id;
            if (! $apiId) {
                continue;
            }
            $key = $apiId.'|'.$result->security_test_definition_id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $latestByApi[$apiId][] = $result;
        }

        $findingsByApi = $findings->groupBy('discovered_api_id');

        $ledger = [];
        $totals = [
            'applicable' => 0,
            'completed' => 0,
            'failed' => 0,
            'blocked' => 0,
            'inconclusive' => 0,
            'not_tested' => 0,
            'not_applicable' => 0,
        ];
        $apiRows = [];
        $riskLevel = 'unknown';

        foreach ($apis as $api) {
            $row = $this->apiLedger($api, $latestByApi[$api->id] ?? [], $findingsByApi->get($api->id, collect()));
            $apiRows[] = $row;

            foreach ($row['tests'] as $key => $value) {
                if (array_key_exists($key, $totals)) {
                    $totals[$key] += $value;
                }
            }

            if ((self::RISK_ORDER[$row['risk_level']] ?? 0) > (self::RISK_ORDER[$riskLevel] ?? 0)) {
                $riskLevel = $row['risk_level'];
            }
        }

        $assessed = count(array_filter($apiRows, static fn (array $row): bool => $row['tests']['applicable'] > 0));
        $coverage = $totals['applicable'] > 0
            ? round(($totals['completed'] / $totals['applicable']) * 100, 2)
            : 0;

        return [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
            ],
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'apis_total' => count($apiRows),
                'apis_assessed' => $assessed,
                'apis_never_assessed' => count($apiRows) - $assessed,
                'coverage_percentage' => $coverage,
                'risk_level' => $riskLevel,
                'tests' => $totals,
                'open_findings' => [
                    'total' => $findings->count(),
                    'critical' => $findings->where('severity', 'Critical')->count(),
                    'high' => $findings->where('severity', 'High')->count(),
                    'medium' => $findings->where('severity', 'Medium')->count(),
                    'low' => $findings->where('severity', 'Low')->count(),
                ],
                'limitations' => [
                    'Discovery is gateway-driven; APIs absent from the gateway are not counted.',
                    'Blocked, inconclusive and not-tested checks are not treated as passed.',
                    'Coverage describes what was actually tested, not an assurance claim.',
                ],
            ],
            'apis' => $apiRows,
        ];
    }

    /**
     * @param  array<int, AssessmentResult>  $results
     */
    private function apiLedger(DiscoveredApi $api, array $results, $findings): array
    {
        $counts = [
            'passed' => 0,
            'failed' => 0,
            'blocked' => 0,
            'inconclusive' => 0,
            'not_tested' => 0,
            'not_applicable' => 0,
        ];
        $lastAssessedAt = null;

        foreach ($results as $result) {
            $status = (string) $result->status;
            $bucket = match ($status) {
                'Passed' => 'passed',
                'Failed' => 'failed',
                'Blocked' => 'blocked',
                'Inconclusive' => 'inconclusive',
                'Not Applicable' => 'not_applicable',
                default => 'not_tested',
            };
            $counts[$bucket]++;

            if ($result->executed_at !== null) {
                $current = $lastAssessedAt;
                if ($current === null || $result->executed_at->greaterThan($current)) {
                    $lastAssessedAt = $result->executed_at;
                }
            }
        }

        $applicable = array_sum($counts) - $counts['not_applicable'];
        $completed = $counts['passed'] + $counts['failed'];
        $coverage = $applicable > 0 ? round(($completed / $applicable) * 100, 2) : 0;

        $severityCounts = [
            'critical' => $findings->where('severity', 'Critical')->count(),
            'high' => $findings->where('severity', 'High')->count(),
            'medium' => $findings->where('severity', 'Medium')->count(),
            'low' => $findings->where('severity', 'Low')->count(),
            'informational' => $findings->where('severity', 'Informational')->count(),
        ];

        [$riskScore, $riskFactors, $riskLevel] = $this->risk(
            $api,
            $counts,
            $applicable,
            $completed,
            $severityCounts
        );

        return [
            'id' => $api->id,
            'name' => $api->name,
            'path' => $api->path,
            'methods' => $api->methods,
            'status' => $api->status,
            'exposure' => $api->exposure,
            'removed_from_gateway' => (bool) $api->removed_from_gateway,
            'last_assessed_at' => $lastAssessedAt?->toIso8601String(),
            'tests' => [
                'total' => array_sum($counts),
                'applicable' => $applicable,
                'completed' => $completed,
                'passed' => $counts['passed'],
                'failed' => $counts['failed'],
                'blocked' => $counts['blocked'],
                'inconclusive' => $counts['inconclusive'],
                'not_tested' => $counts['not_tested'],
                'not_applicable' => $counts['not_applicable'],
            ],
            'coverage_percentage' => $coverage,
            'open_findings' => $findings->count(),
            'open_findings_by_severity' => $severityCounts,
            'risk_score' => $riskScore,
            'risk_level' => $riskLevel,
            'risk_factors' => $riskFactors,
        ];
    }

    /**
     * Explainable risk score. Every point added is reported as a factor.
     *
     * @return array{0: int, 1: array<int, array<string, mixed>>, 2: string}
     */
    private function risk(
        DiscoveredApi $api,
        array $counts,
        int $applicable,
        int $completed,
        array $severityCounts
    ): array {
        $score = 0;
        $factors = [];

        foreach (self::FINDING_WEIGHTS as $severity => $weight) {
            $count = (int) ($severityCounts[$severity] ?? 0);
            if ($count > 0) {
                $points = min(60, $weight * $count);
                $score += $points;
                $factors[] = [
                    'factor' => 'open_findings_'.$severity,
                    'points' => $points,
                    'detail' => $count.' open '.$severity.' finding(s).',
                ];
            }
        }

        if (strtolower((string) $api->exposure) === 'external') {
            $score += 10;
            $factors[] = [
                'factor' => 'external_exposure',
                'points' => 10,
                'detail' => 'The API is labelled as externally exposed.',
            ];
        }

        if ($counts['failed'] > 0) {
            $points = min(30, 8 * $counts['failed']);
            $score += $points;
            $factors[] = [
                'factor' => 'failed_checks',
                'points' => $points,
                'detail' => $counts['failed'].' check(s) failed.',
            ];
        }

        if ($applicable === 0) {
            $score += 20;
            $factors[] = [
                'factor' => 'not_assessed',
                'points' => 20,
                'detail' => 'No assessment results exist for this API.',
            ];
        } elseif ($completed < $applicable) {
            $points = min(20, 20 - (int) round(($completed / max(1, $applicable)) * 20));
            if ($points > 0) {
                $score += $points;
                $factors[] = [
                    'factor' => 'incomplete_coverage',
                    'points' => $points,
                    'detail' => ($applicable - $completed).' applicable check(s) did not complete.',
                ];
            }
        }

        $score = max(0, min(100, $score));

        if ($applicable === 0) {
            $level = 'unknown';
        } elseif ($score >= 70) {
            $level = 'critical';
        } elseif ($score >= 50) {
            $level = 'high';
        } elseif ($score >= 30) {
            $level = 'medium';
        } else {
            $level = 'low';
        }

        return [$score, $factors, $level];
    }
}
