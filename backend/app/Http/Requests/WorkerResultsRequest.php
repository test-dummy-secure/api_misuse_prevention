<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class WorkerResultsRequest extends FormRequest
{
    public const STATUSES = [
        'Passed',
        'Failed',
        'Inconclusive',
        'Blocked',
        'Not Applicable',
        'Not Tested',
    ];

    public const SEVERITIES = [
        'Critical',
        'High',
        'Medium',
        'Low',
        'Informational',
    ];

    public const CLASSIFICATIONS = [
        'Verified Vulnerability',
        'Potential Vulnerability',
        'Configuration Weakness',
        'Informational',
        'Inconclusive',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'assessment_run_id' => ['required', 'integer', 'exists:assessment_runs,id'],
            'assessment_api_item_id' => ['required', 'integer', 'exists:assessment_api_items,id'],
            'security_test_definition_id' => ['nullable', 'integer', 'exists:security_test_definitions,id'],
            'test_key' => ['nullable', 'string', 'max:100', 'exists:security_test_definitions,key'],
            'status' => ['required', 'string', Rule::in(self::STATUSES)],
            'severity' => ['nullable', 'string', Rule::in(self::SEVERITIES)],
            'finding_classification' => ['nullable', 'string', Rule::in(self::CLASSIFICATIONS)],
            'summary' => ['nullable', 'string', 'max:10000'],
            'impact' => ['nullable', 'string', 'max:10000'],
            'recommendation' => ['nullable', 'string', 'max:10000'],
            'executed_at' => ['nullable', 'date'],
            'evidence' => ['nullable', 'array', 'max:50'],
            'evidence.*.type' => ['required', 'string', 'max:60'],
            'evidence.*.request_redacted' => ['nullable', 'array'],
            'evidence.*.response_redacted' => ['nullable', 'array'],
            'evidence.*.metadata' => ['nullable', 'array'],
            'evidence.*.assertions' => ['nullable', 'array'],
            'evidence.*.artifact_path' => ['nullable', 'string', 'max:1024'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->filled('security_test_definition_id') && ! $this->filled('test_key')) {
                $validator->errors()->add(
                    'security_test_definition_id',
                    'Provide either security_test_definition_id or test_key.'
                );
            }
        });
    }
}
