<?php

namespace App\Services\Assessment;

use App\Models\AssessmentApiItem;
use App\Models\AssessmentCredential;
use App\Models\AssessmentResult;
use App\Models\AssessmentRun;
use App\Models\DiscoveredApi;
use App\Models\SecurityTestDefinition;
use App\Services\AuditService;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;

class AssessmentOrchestrator
{
    /**
     * Test definitions whose applicability marks them as metadata-only do not
     * send traffic to the target API. They are the only checks allowed in
     * passive mode and are never auto-selected in safe_active mode.
     */
    private const MODE_PASSIVE = 'passive';
    private const MODE_SAFE_ACTIVE = 'safe_active';
    private const MODE_DEEP = 'deep';

    private const SUPPORTED_MODES = [
        self::MODE_PASSIVE,
        self::MODE_SAFE_ACTIVE,
    ];

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function create(array $data, int $actorId): AssessmentRun
    {
        $engine = $data['engine'] ?? 'custom';
        $mode = $this->normaliseMode($data['mode'] ?? null);

        if ($mode === self::MODE_DEEP) {
            throw ValidationException::withMessages([
                'mode' => 'Deep mode is not enabled in this deployment. Use passive or safe_active.',
            ]);
        }

        $run = AssessmentRun::create([
            'project_id' => $data['project_id'],
            'environment_id' => $data['environment_id'] ?? null,
            'assessment_credential_id' => $data['assessment_credential_id'] ?? null,
            'initiated_by' => $actorId,
            'approved_by' => $data['approved'] ? $actorId : null,
            'status' => 'pending',
            'mode' => $mode,
            'scope' => [
                'api_ids' => array_values(array_unique($data['api_ids'])),
                'test_keys' => array_values(array_unique($data['test_keys'] ?? [])),
                'engine' => $engine,
                'mode' => $mode,
                'approved' => (bool) $data['approved'],
                'rate_limit_per_second' => $data['rate_limit_per_second'] ?? 2,
                'max_requests' => $data['max_requests'] ?? 20,
                'allow_http' => (bool) ($data['allow_http'] ?? false),
                // Optional explicit context for authorization checks.
                'secondary_credential_id' => $data['secondary_credential_id'] ?? null,
                'forbidden_credential_id' => $data['forbidden_credential_id'] ?? null,
                'bola_object_id' => $data['bola_object_id'] ?? null,
                'bola_expect_denied' => (bool) ($data['bola_expect_denied'] ?? false),
                'bfla_expect_denied' => (bool) ($data['bfla_expect_denied'] ?? false),
                'required_role' => $data['required_role'] ?? null,
            ],
            'approved_at' => $data['approved'] ? now() : null,
        ]);

        foreach ($data['api_ids'] as $apiId) {
            AssessmentApiItem::create([
                'assessment_run_id' => $run->id,
                'discovered_api_id' => $apiId,
                'status' => 'pending',
            ]);
        }

        $this->audit->record('assessment.created', $run, [], [
            'project_id' => $run->project_id,
            'environment_id' => $run->environment_id,
            'api_count' => count($data['api_ids']),
            'approved' => (bool) $data['approved'],
            'mode' => $run->mode,
        ], $actorId);

        return $run;
    }

    public function start(AssessmentRun $run, int $actorId): AssessmentRun
    {
        $scope = is_array($run->scope) ? $run->scope : [];
        $runMode = $this->normaliseMode($run->mode ?? ($scope['mode'] ?? null));

        // Passive runs send no target traffic, so they do not need the active
        // testing authorization flag. Every traffic-sending mode still does.
        if ($runMode !== self::MODE_PASSIVE && (! ($scope['approved'] ?? false) || ! $run->approved_at)) {
            throw ValidationException::withMessages([
                'approved' => 'The assessment requires explicit authorization before it can start.',
            ]);
        }

        if (in_array($run->status, ['completed', 'running'], true)) {
            return $run;
        }

        $run->update(['status' => 'running', 'started_at' => now(), 'error_message' => null]);
        $dispatched = 0;
        $credential = $run->assessment_credential_id ? AssessmentCredential::find($run->assessment_credential_id) : null;
        $secondaryCredential = !empty($scope['secondary_credential_id']) ? AssessmentCredential::find($scope['secondary_credential_id']) : null;
        $forbiddenCredential = !empty($scope['forbidden_credential_id']) ? AssessmentCredential::find($scope['forbidden_credential_id']) : null;

        foreach ($run->items()->with('discoveredApi.gatewayConnection')->get() as $item) {
            $item->update(['status' => 'running']);
            $dispatched += $this->dispatchForItem($run, $item, $scope, $credential, $secondaryCredential, $forbiddenCredential);
        }

        if ($dispatched === 0) {
            $run->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);
        }

        $this->audit->record('assessment.started', $run, [], [
            'job_count' => $dispatched,
        ], $actorId);

        return $run->fresh();
    }

    public function cancel(AssessmentRun $run, int $actorId): AssessmentRun
    {
        Redis::set('security:cancel:'.$run->id, '1');
        $run->update([
            'status' => 'cancelled',
            'completed_at' => now(),
            'error_message' => 'Cancelled by operator.',
        ]);
        $run->items()->whereIn('status', ['pending', 'running'])->update(['status' => 'cancelled']);

        $this->audit->record('assessment.cancelled', $run, [], [], $actorId);
        return $run->fresh();
    }

    public function retry(AssessmentRun $run, int $actorId): AssessmentRun
    {
        Redis::del('security:cancel:'.$run->id);
        $run->update(['status' => 'running', 'started_at' => now(), 'completed_at' => null, 'error_message' => null]);
        $scope = is_array($run->scope) ? $run->scope : [];
        $dispatched = 0;
        $credential = $run->assessment_credential_id ? AssessmentCredential::find($run->assessment_credential_id) : null;
        $secondaryCredential = !empty($scope['secondary_credential_id']) ? AssessmentCredential::find($scope['secondary_credential_id']) : null;
        $forbiddenCredential = !empty($scope['forbidden_credential_id']) ? AssessmentCredential::find($scope['forbidden_credential_id']) : null;

        foreach ($run->items()->with('discoveredApi.gatewayConnection')->get() as $item) {
            $failedResults = $item->results()->whereIn('status', ['Failed', 'Inconclusive', 'Blocked', 'Not Tested'])->get();

            foreach ($failedResults as $result) {
                $result->update(['status' => 'Pending', 'executed_at' => null]);
                $item->update(['status' => 'running']);
                $this->dispatchResult($run, $item, $result, $scope, $credential, $secondaryCredential, $forbiddenCredential);
                $dispatched++;
            }
        }

        if ($dispatched === 0) {
            $run->update(['status' => 'completed', 'completed_at' => now()]);
        }

        $this->audit->record('assessment.retry', $run, [], ['job_count' => $dispatched], $actorId);
        return $run->fresh();
    }

    private function dispatchForItem(AssessmentRun $run, AssessmentApiItem $item, array $scope, ?AssessmentCredential $credential = null): int
    {
        $api = $item->discoveredApi;
        if (! $api || $api->status === 'removed_from_gateway') {
            $item->update(['status' => 'blocked']);
            return 0;
        }

        $definitions = $this->definitionsFor(
            $api,
            $scope['test_keys'] ?? [],
            $scope['engine'] ?? 'custom',
            $this->normaliseMode($scope['mode'] ?? null)
        );
        $dispatched = 0;

        foreach ($definitions as $definition) {
            $result = AssessmentResult::updateOrCreate(
                [
                    'assessment_api_item_id' => $item->id,
                    'security_test_definition_id' => $definition->id,
                ],
                [
                    'assessment_run_id' => $run->id,
                    'status' => 'Pending',
                    'severity' => $definition->severity_default,
                    'finding_classification' => 'Inconclusive',
                ]
            );

            $this->dispatchResult($run, $item, $result, $scope, $credential);
            $dispatched++;
        }

        if ($dispatched === 0) {
            $item->update(['status' => 'completed']);
        }

        return $dispatched;
    }

    private function definitionsFor(
        DiscoveredApi $api,
        array $testKeys,
        string $engine = 'custom',
        string $mode = self::MODE_SAFE_ACTIVE
    ): array {
        $query = SecurityTestDefinition::query()->where('active', true);
        // Passive mode always evaluates every metadata-only definition; an
        // active-mode test-key allowlist does not apply to it.
        if ($testKeys !== [] && $mode !== self::MODE_PASSIVE) {
            $query->whereIn('key', $testKeys);
        }

        if ($mode !== self::MODE_PASSIVE && $engine === 'zap' && $testKeys === []) {
            $query->where('key', 'zap.passive_scan');
        }
        if ($mode !== self::MODE_PASSIVE && $engine === 'all' && $testKeys === []) {
            // Run custom checks plus both ZAP scans in one run.
            $query->where(function ($q) {
                $q->where('key', 'not like', 'zap.%')
                  ->orWhereIn('key', ['zap.passive_scan', 'zap.active_scan']);
            });
        }

        $methods = array_map('strtoupper', $api->methods ?? []);
        $categories = $api->categoryMappings()->with('category')->get()
            ->map(fn ($mapping) => strtolower($mapping->category->slug ?? ''))
            ->filter()
            ->all();

        return $query->get()->filter(function (SecurityTestDefinition $definition) use ($methods, $categories, $engine, $testKeys, $mode): bool {
            $isZap = str_starts_with($definition->key, 'zap.');

            if ($mode !== self::MODE_PASSIVE && $engine === 'zap' && ! $isZap) {
                return false;
            }
            if ($mode !== self::MODE_PASSIVE && $engine === 'custom' && $isZap && ! in_array($definition->key, $testKeys, true)) {
                return false;
            }

            $applicability = $definition->applicability ?? [];
            $isExplicit = in_array($definition->key, $testKeys, true);
            $isMetadataOnly = strtolower((string) ($applicability['execution'] ?? '')) === 'metadata';
            $isOptIn = (bool) ($applicability['opt_in'] ?? false);

            // Passive mode is metadata-only by design: it never sends a request
            // to the target API.
            if ($mode === self::MODE_PASSIVE) {
                return $isMetadataOnly;
            }

            // Opt-in definitions (gateway audit, business logic, input
            // validation) only run when an operator selects them explicitly.
            // This keeps the default safe_active selection unchanged.
            if ($isExplicit && ($isOptIn || $isMetadataOnly)) {
                return true;
            }

            if (($isOptIn || $isMetadataOnly) && ! $isExplicit) {
                return false;
            }

            $requiredMethods = array_map('strtoupper', $applicability['methods'] ?? []);
            $hasWildcardMethod = in_array('*', $methods, true) || in_array('ANY', $methods, true);
            // BFLA is commonly tested on privileged read endpoints too; worker is read-only safe mode.
            if ($definition->key === 'BFLA_FUNCTION_ACCESS' && $requiredMethods !== []) {
                $requiredMethods = array_values(array_unique(array_merge($requiredMethods, ['GET', 'HEAD', 'OPTIONS'])));
            }
            if ($requiredMethods !== [] && ! $hasWildcardMethod && array_intersect($requiredMethods, $methods) === []) {
                return false;
            }

            if ($isZap) {
                return true;
            }

            $category = strtolower($definition->category);
            return $categories === [] || in_array($category, $categories, true)
                || in_array($category, ['configuration', 'authorization'], true);
        })->values()->all();
    }

    /**
     * Normalise an assessment mode. Unknown or missing values fall back to the
     * current read-only behaviour so existing payloads keep working unchanged.
     */
    private function normaliseMode(?string $mode): string
    {
        $mode = strtolower(trim((string) $mode));

        if ($mode === self::MODE_DEEP) {
            return self::MODE_DEEP;
        }

        return in_array($mode, self::SUPPORTED_MODES, true)
            ? $mode
            : self::MODE_SAFE_ACTIVE;
    }

    private function dispatchResult(
        AssessmentRun $run,
        AssessmentApiItem $item,
        AssessmentResult $result,
        array $scope,
        ?AssessmentCredential $credential = null,
        ?AssessmentCredential $secondaryCredential = null,
        ?AssessmentCredential $forbiddenCredential = null
    ): void {
        $api = $item->discoveredApi;
        $environment = $run->environment;
        $baseUrl = rtrim((string) ($environment?->base_url ?? config('app.url')), '/');
        $path = (string) ($api->path ?? '/');
        $url = str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
            ? $path
            : $baseUrl.'/'.ltrim($path, '/');

        $method = in_array(strtoupper($api->methods[0] ?? 'GET'), ['GET', 'HEAD', 'OPTIONS'], true)
            ? strtoupper($api->methods[0])
            : 'GET';

        $definition = $result->testDefinition;
        $allowHosts = [];
        $parsedHost = parse_url($baseUrl, PHP_URL_HOST);
        if (is_string($parsedHost) && $parsedHost !== '') {
            $allowHosts[] = $parsedHost;
        }

        $isZap = str_starts_with($definition->key, 'zap.');
        $assessmentMode = $this->normaliseMode($scope['mode'] ?? null);
        $isMetadataOnly = strtolower((string) (($definition->applicability ?? [])['execution'] ?? '')) === 'metadata';
        $mode = $isMetadataOnly
            ? 'metadata'
            : ($assessmentMode === self::MODE_PASSIVE
                ? 'passive'
                : ($isZap
                    ? (str_contains($definition->key, 'active') ? 'active-authorized' : 'passive')
                    : 'active-authorized'));

        $headers = $this->credentialHeaders($credential);
        $secondaryHeaders = $this->credentialHeaders($secondaryCredential);
        $forbiddenHeaders = $this->credentialHeaders($forbiddenCredential);

        $metadata = [
            'environment' => $environment?->slug,
            'gateway_resource_id' => $api->external_route_id,
            'engine' => $scope['engine'] ?? 'custom',
            'auth_profile' => $credential?->name,
            'assessment_mode' => $assessmentMode,
            // Read-only gateway metadata used by the gateway policy audit. These
            // values already exist in DiscoveredApi; nothing new is fetched.
            'gateway_path' => $api->path,
            'gateway_methods' => $api->methods,
            'gateway_hosts' => $api->hosts,
            'gateway_service' => $api->service_name,
            'gateway_exposure' => $api->exposure,
            'gateway_status' => $api->status,
            'gateway_type' => $api->gatewayConnection?->type,
            'gateway_labels' => is_array($api->labels) ? $api->labels : (object) [],
            'gateway_plugins' => is_array($api->plugins) ? $api->plugins : (object) [],
        ];

        // Explicit BOLA/BFLA context (no guessing). Only include when provided.
        if (!empty($scope['bola_object_id'])) {
            $metadata['object_id'] = (string) $scope['bola_object_id'];
        }
        if (!empty($scope['bola_expect_denied'])) {
            $metadata['bola_expect_denied'] = true;
            $metadata['object_owned_by_primary'] = true;
        }
        if (!empty($scope['bfla_expect_denied'])) {
            $metadata['bfla_expect_denied'] = true;
        }
        if (!empty($scope['required_role'])) {
            $metadata['required_role'] = (string) $scope['required_role'];
        }

        $payload = [
            'assessment_run_id' => $run->id,
            'assessment_result_id' => $result->id,
            'assessment_api_item_id' => $item->id,
            'api' => [
                'id' => $api->external_route_id,
                'method' => $method,
                'url' => $url,
                'path' => $path,
                'headers' => $headers !== [] ? $headers : (object) [],
                'secondary_headers' => $secondaryHeaders !== [] ? $secondaryHeaders : (object) [],
                'forbidden_headers' => $forbiddenHeaders !== [] ? $forbiddenHeaders : (object) [],
                'metadata' => $metadata,
            ],
            'test' => [
                'key' => $definition->key,
                'category' => $definition->category,
                'owasp' => $definition->owasp_refs[0] ?? null,
                'applicability' => is_array($definition->applicability) ? $definition->applicability : (object) [],
            ],
            'scope' => [
                'allow_hosts' => $allowHosts,
                'approved_environments' => $environment ? [$environment->slug] : [],
                'rate_limit_per_second' => (float) ($scope['rate_limit_per_second'] ?? 2),
                'timeout_seconds' => $isZap ? 300 : 15,
                'max_requests' => (int) ($scope['max_requests'] ?? 20),
                'require_explicit_approval' => true,
                'allow_http' => (bool) ($scope['allow_http'] ?? false),
            ],
            'environment' => $environment?->slug,
            'approval' => [
                'approved' => true,
                'approved_by' => (string) ($run->approved_by ?? $run->initiated_by),
                'approval_id' => (string) $run->id,
                'approved_at' => $run->approved_at?->toIso8601String(),
            ],
            'mode' => $mode,
        ];

        Redis::rpush('security:jobs', json_encode($payload, JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, string>
     */
    private function credentialHeaders(?AssessmentCredential $credential): array
    {
        if (! $credential) {
            return [];
        }

        $secret = (string) $credential->secret;
        if ($secret === '') {
            return [];
        }

        $headerName = trim((string) ($credential->header_name ?? ''));

        return match ($credential->auth_type) {
            'bearer' => ['Authorization' => 'Bearer '.$secret],
            'basic' => ['Authorization' => 'Basic '.base64_encode($secret)],
            'api_key_header', 'custom_header' => $headerName !== '' ? [$headerName => $secret] : [],
            default => [],
        };
    }
}
