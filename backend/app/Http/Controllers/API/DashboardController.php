<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AssessmentApiItem;
use App\Models\AssessmentRun;
use App\Models\AuditLog;
use App\Models\DiscoveredApi;
use App\Models\GatewayConnection;
use App\Models\Project;
use App\Models\SecurityFinding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $projectIds = Project::query()
            ->where('owner_id', $userId)
            ->pluck('id');

        if ($projectIds->isEmpty()) {
            return response()->json([
                'gateways' => 0,
                'projects' => 0,
                'discovered_apis' => 0,
                'assessed_apis' => 0,
                'pending_assessments' => 0,
                'findings' => 0,
                'critical_high_findings' => 0,
                'latest_activity' => [],
            ]);
        }

        $discoveredApis = DiscoveredApi::query()->whereIn('project_id', $projectIds);
        $gateways = GatewayConnection::query()->whereIn('project_id', $projectIds)->count();
        $discoveredCount = (clone $discoveredApis)->count();

        $assessedCount = AssessmentApiItem::query()
            ->whereIn('discovered_api_id', (clone $discoveredApis)->select('id'))
            ->distinct()
            ->count('discovered_api_id');

        $pendingAssessments = AssessmentRun::query()
            ->whereIn('project_id', $projectIds)
            ->where('status', 'pending')
            ->count();

        $findingsQuery = SecurityFinding::query()
            ->whereIn('discovered_api_id', (clone $discoveredApis)->select('id'));

        $findings = (clone $findingsQuery)->count();
        $criticalHighFindings = (clone $findingsQuery)
            ->whereRaw('LOWER(severity) IN (?, ?)', ['critical', 'high'])
            ->count();

        $latestActivity = AuditLog::query()
            ->with('user:id,name,email')
            ->where('user_id', $userId)
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->map(static fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'subject_type' => $log->auditable_type ? class_basename($log->auditable_type) : null,
                'subject_id' => $log->auditable_id,
                'actor' => $log->user?->name ?? $log->user?->email ?? null,
                'user' => $log->user ? [
                    'id' => $log->user->id,
                    'name' => $log->user->name,
                    'email' => $log->user->email,
                ] : null,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json([
            'gateways' => (int) $gateways,
            'projects' => (int) $projectIds->count(),
            'discovered_apis' => (int) $discoveredCount,
            'assessed_apis' => (int) $assessedCount,
            'pending_assessments' => (int) $pendingAssessments,
            'findings' => (int) $findings,
            'critical_high_findings' => (int) $criticalHighFindings,
            'latest_activity' => $latestActivity,
        ]);
    }
}
