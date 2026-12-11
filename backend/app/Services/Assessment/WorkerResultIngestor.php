<?php

namespace App\Services\Assessment;

use App\Models\AssessmentApiItem;
use App\Models\AssessmentResult;
use App\Models\AssessmentRun;
use App\Models\FindingEvidence;
use App\Models\SecurityFinding;
use App\Models\SecurityTestDefinition;
use App\Services\AuditService;
use App\Services\RedactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WorkerResultIngestor
{
    private const FINDING_CLASSIFICATIONS = [
        'Verified Vulnerability',
        'Potential Vulnerability',
        'Configuration Weakness',
    ];

    private const TERMINAL_STATUSES = [
        'Passed',
        'Failed',
        'Inconclusive',
        'Blocked',
        'Not Applicable',
        'Not Tested',
    ];

    public function __construct(
        private readonly AuditService $audit,
        private readonly RedactionService $redaction,
    ) {
    }

    /**
     * Persist a worker result, its finding (when applicable) and redacted evidence.
     *
     * @return array{assessment_result_id: int, finding_id: int|null, duplicate?: bool}
     */
    public function ingest(array $payload, ?int $actorId = null): array
    {
        return DB::transaction(function () use ($payload, $actorId): array {
            $run = AssessmentRun::findOrFail($payload['assessment_run_id']);
            $item = AssessmentApiItem::findOrFail($payload['assessment_api_item_id']);

            if ((int) $item->assessment_run_id !== (int) $run->id) {
                throw ValidationException::withMessages([
                    'assessment_api_item_id' => 'The API item does not belong to the assessment run.',
                ]);
            }

            $definition = $this->resolveDefinition($payload);

            $safePayload = $this->redaction->redact($payload);

            // Idempotency guard: collapse an exact duplicate delivery of an
            // already-terminal result instead of recreating findings/evidence.
            // Retry resets a result back to Pending/executed_at=null, so a
            // genuine retry still flows through the normal path below.
            $existing = AssessmentResult::query()
                ->where('assessment_api_item_id', $item->id)
                ->where('security_test_definition_id', $definition->id)
                ->first();

            if ($existing !== null
                && $existing->executed_at !== null
                && in_array((string) $existing->status, self::TERMINAL_STATUSES, true)
                && $this->payloadFingerprint($existing->raw_result) === $this->payloadFingerprint($safePayload)) {
                $existing->loadMissing('findings');

                return [
                    'assessment_result_id' => $existing->id,
                    'finding_id' => $existing->findings->first()?->id,
                    'duplicate' => true,
                ];
            }

            $result = AssessmentResult::updateOrCreate(
                [
                    'assessment_api_item_id' => $item->id,
                    'security_test_definition_id' => $definition->id,
                ],
                [
                    'assessment_run_id' => $run->id,
                    'status' => $payload['status'],
                    'severity' => $payload['severity'] ?? $definition->severity_default,
                    'finding_classification' => $payload['finding_classification'] ?? null,
                    'summary' => $payload['summary'] ?? null,
                    'impact' => $payload['impact'] ?? null,
                    'recommendation' => $payload['recommendation'] ?? null,
                    'raw_result' => $safePayload,
                    'executed_at' => $payload['executed_at'] ?? now(),
                ]
            );

            $classification = $payload['finding_classification'] ?? null;
            $shouldCreateFinding = in_array($classification, self::FINDING_CLASSIFICATIONS, true)
                || $payload['status'] === 'Failed';

            $finding = null;

            if ($shouldCreateFinding) {
                $item->loadMissing('discoveredApi');
                $apiLabel = $item->discoveredApi?->path
                    ?? $item->discoveredApi?->external_route_id
                    ?? ('API #'.$item->discovered_api_id);

                $finding = SecurityFinding::updateOrCreate(
                    ['assessment_result_id' => $result->id],
                    [
                        'discovered_api_id' => $item->discovered_api_id,
                        'title' => Str::limit($definition->name.' - '.$apiLabel, 255, ''),
                        'severity' => $payload['severity'] ?? $definition->severity_default,
                        'classification' => $classification ?? 'Inconclusive',
                        'status' => 'open',
                        'description' => $payload['summary'] ?? null,
                        'impact' => $payload['impact'] ?? null,
                        'recommendation' => $payload['recommendation'] ?? null,
                    ]
                );
            } else {
                SecurityFinding::query()
                    ->where('assessment_result_id', $result->id)
                    ->update(['status' => 'resolved']);
            }

            FindingEvidence::query()
                ->where('assessment_result_id', $result->id)
                ->delete();

            foreach (($payload['evidence'] ?? []) as $evidence) {
                $metadata = is_array($evidence['metadata'] ?? null) ? $evidence['metadata'] : [];

                if (isset($evidence['assertions']) && is_array($evidence['assertions'])) {
                    $metadata['assertions'] = $evidence['assertions'];
                }

                FindingEvidence::create([
                    'security_finding_id' => $finding?->id,
                    'assessment_result_id' => $result->id,
                    'type' => $evidence['type'],
                    'redacted_request' => $this->redaction->redact($evidence['request_redacted'] ?? []),
                    'redacted_response' => $this->redaction->redact($evidence['response_redacted'] ?? []),
                    'metadata' => $this->redaction->redact($metadata),
                    'artifact_path' => $evidence['artifact_path'] ?? null,
                ]);
            }

            $remainingTests = $item->results()
                ->whereIn('status', ['Pending', 'Running'])
                ->count();

            if ($remainingTests === 0) {
                $item->update(['status' => 'completed']);
            }

            $remainingItems = $run->items()
                ->whereIn('status', ['pending', 'running', 'retry'])
                ->count();

            if ($remainingItems === 0 && $run->status !== 'cancelled') {
                $run->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'error_message' => null,
                ]);
            } elseif ($run->status !== 'completed') {
                $run->update([
                    'status' => 'running',
                    'started_at' => $run->started_at ?? now(),
                ]);
            }

            $this->audit->record(
                'worker.result.received',
                $result,
                [],
                [
                    'assessment_run_id' => $run->id,
                    'assessment_api_item_id' => $item->id,
                    'assessment_result_id' => $result->id,
                    'finding_id' => $finding?->id,
                    'status' => $result->status,
                    'severity' => $result->severity,
                    'evidence_count' => count($payload['evidence'] ?? []),
                ],
                $actorId
            );

            return [
                'assessment_result_id' => $result->id,
                'finding_id' => $finding?->id,
            ];
        });
    }

    /**
     * Stable fingerprint of a redacted result payload used to detect exact
     * duplicate worker deliveries.
     */
    private function payloadFingerprint(mixed $payload): string
    {
        $stable = is_array($payload) ? $payload : [];

        // Timing fields differ between two deliveries of the same result and
        // must not defeat duplicate detection.
        foreach (['started_at', 'finished_at', 'executed_at', 'requests_sent', 'duration_ms'] as $key) {
            unset($stable[$key]);
        }

        $encoded = json_encode($stable, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', $encoded === false ? serialize($stable) : $encoded);
    }

    private function resolveDefinition(array $payload): SecurityTestDefinition
    {
        $definition = null;

        if (! empty($payload['security_test_definition_id'])) {
            $definition = SecurityTestDefinition::find($payload['security_test_definition_id']);
        }

        if (! $definition && ! empty($payload['test_key'])) {
            $definition = SecurityTestDefinition::where('key', $payload['test_key'])->first();
        }

        if (! $definition && ! empty($payload['test_key']) && str_starts_with((string) $payload['test_key'], 'zap.')) {
            $key = (string) $payload['test_key'];
            $definition = SecurityTestDefinition::firstOrCreate(
                ['key' => $key],
                [
                    'name' => $payload['test_name'] ?? ('ZAP: '.$key),
                    'category' => 'zap',
                    'description' => $payload['test_description'] ?? 'Auto-created from OWASP ZAP alert.',
                    'owasp_refs' => isset($payload['owasp_refs']) && is_array($payload['owasp_refs']) ? $payload['owasp_refs'] : [],
                    'applicability' => ['methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS']],
                    'severity_default' => $payload['severity'] ?? 'Medium',
                    'active' => true,
                ]
            );
        }

        if (! $definition) {
            throw ValidationException::withMessages([
                'test_key' => 'No matching security test definition was found.',
            ]);
        }

        return $definition;
    }
}
