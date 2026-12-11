<?php

namespace Database\Seeders;

use App\Models\SecurityTestDefinition;
use Illuminate\Database\Seeder;

class SecurityTestDefinitionSeeder extends Seeder
{
    public function run(): void
    {
        $definitions = [
            [
                'key' => 'BOLA_OBJECT_ACCESS',
                'name' => 'Object-Level Authorization (BOLA/IDOR)',
                'category' => 'authorization',
                'description' => 'Check whether one identity can access another identity object by changing an object identifier.',
                'owasp_refs' => ['API1:2023'],
                'applicability' => [
                    'methods' => ['GET', 'PUT', 'PATCH', 'DELETE'],
                    'requires' => ['object_identifier'],
                ],
                'severity_default' => 'High',
                'active' => true,
            ],
            [
                'key' => 'BROKEN_AUTH_TOKEN_HANDLING',
                'name' => 'Authentication Token Handling',
                'category' => 'authentication',
                'description' => 'Check missing, invalid, expired or tampered authentication token handling.',
                'owasp_refs' => ['API2:2023'],
                'applicability' => [
                    'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
                    'requires' => ['auth_context'],
                ],
                'severity_default' => 'Critical',
                'active' => true,
            ],
            [
                'key' => 'OBJECT_PROPERTY_EXPOSURE',
                'name' => 'Excessive Object Property Exposure',
                'category' => 'data_exposure',
                'description' => 'Review responses for sensitive object properties that should not be exposed to the caller.',
                'owasp_refs' => ['API3:2023'],
                'applicability' => [
                    'methods' => ['GET', 'POST', 'PUT', 'PATCH'],
                    'requires' => ['response_body'],
                ],
                'severity_default' => 'High',
                'active' => true,
            ],
            [
                'key' => 'RATE_LIMIT_POLICY',
                'name' => 'Unrestricted Resource Consumption',
                'category' => 'rate_limiting',
                'description' => 'Review gateway rate-limit policy and controlled low-volume behavior against configured limits.',
                'owasp_refs' => ['API4:2023'],
                'applicability' => [
                    'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
                    'requires' => ['rate_limit_policy'],
                ],
                'severity_default' => 'Medium',
                'active' => true,
            ],
            [
                'key' => 'BFLA_FUNCTION_ACCESS',
                'name' => 'Function-Level Authorization (BFLA)',
                'category' => 'authorization',
                'description' => 'Check whether lower-privileged identities can invoke privileged functions.',
                'owasp_refs' => ['API5:2023'],
                'applicability' => [
                    'methods' => ['POST', 'PUT', 'PATCH', 'DELETE'],
                    'requires' => ['role_context'],
                ],
                'severity_default' => 'High',
                'active' => true,
            ],
            [
                'key' => 'SECURITY_CONFIG_REVIEW',
                'name' => 'Gateway Security Configuration Review',
                'category' => 'configuration',
                'description' => 'Review gateway metadata for HTTPS, CORS, authentication and rate-limit policy weaknesses.',
                'owasp_refs' => ['API8:2023'],
                'applicability' => [
                    'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
                    'requires' => ['gateway_metadata'],
                ],
                'severity_default' => 'Medium',
                'active' => true,
            ],
            [
                'key' => 'GATEWAY_POLICY_AUDIT',
                'name' => 'Gateway Policy Audit',
                'category' => 'gateway_configuration',
                'description' => 'Review gateway route metadata (authentication, rate limiting, CORS, IP restriction, schema validation) without sending requests to the target API.',
                'owasp_refs' => ['API8:2023', 'API4:2023'],
                'applicability' => [
                    'methods' => [],
                    'requires' => ['gateway_metadata'],
                    // Metadata-only checks run without target traffic and are
                    // the only checks eligible in passive mode.
                    'execution' => 'metadata',
                    'opt_in' => true,
                ],
                'severity_default' => 'Medium',
                'active' => true,
            ],
            [
                'key' => 'BUSINESS_LOGIC_INVARIANTS',
                'name' => 'Business Logic Invariants (read-only)',
                'category' => 'business_logic',
                'description' => 'Evaluate operator-declared, read-only business invariant expectations against a GET response. No state-changing requests are sent.',
                'owasp_refs' => ['API6:2023'],
                'applicability' => [
                    'methods' => ['GET', 'HEAD'],
                    'requires' => ['read_only_invariants'],
                    'opt_in' => true,
                ],
                'severity_default' => 'Medium',
                'active' => true,
            ],
            [
                'key' => 'INPUT_VALIDATION_REFLECTION',
                'name' => 'Input Validation Reflection Probe',
                'category' => 'input_validation',
                'description' => 'Append a harmless marker to a GET query parameter and review the response for reflection, SQL error signatures or verbose debug output. Never attempts exploitation.',
                'owasp_refs' => ['API3:2023'],
                'applicability' => [
                    'methods' => ['GET'],
                    'requires' => ['benign_input_probe'],
                    'opt_in' => true,
                ],
                'severity_default' => 'Medium',
                'active' => true,
            ],
            [
                'key' => 'zap.passive_scan',
                'name' => 'OWASP ZAP Passive Scan',
                'category' => 'zap',
                'description' => 'Run OWASP ZAP passive analysis against the target API endpoint through the ZAP proxy. Passive scan does not send attack payloads.',
                'owasp_refs' => ['API8:2023'],
                'applicability' => [
                    'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'],
                    'requires' => ['zap'],
                ],
                'severity_default' => 'Medium',
                'active' => true,
            ],
            [
                'key' => 'zap.active_scan',
                'name' => 'OWASP ZAP Active Scan',
                'category' => 'zap',
                'description' => 'Run OWASP ZAP active scan against the target API endpoint. Requires explicit authorization and should be used only in approved environments.',
                'owasp_refs' => ['API1:2023', 'API8:2023'],
                'applicability' => [
                    'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'],
                    'requires' => ['zap', 'explicit_approval'],
                ],
                'severity_default' => 'High',
                'active' => true,
            ],
        ];

        foreach ($definitions as $definition) {
            SecurityTestDefinition::updateOrCreate(
                ['key' => $definition['key']],
                $definition
            );
        }
    }
}
