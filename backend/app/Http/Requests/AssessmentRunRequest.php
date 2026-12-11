<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssessmentRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'environment_id' => ['nullable', 'integer', 'exists:environments,id'],
            'assessment_credential_id' => ['nullable', 'integer', 'exists:assessment_credentials,id'],
            'secondary_credential_id' => ['nullable', 'integer', 'exists:assessment_credentials,id', 'different:assessment_credential_id'],
            'forbidden_credential_id' => ['nullable', 'integer', 'exists:assessment_credentials,id', 'different:assessment_credential_id'],
            'api_ids' => ['required', 'array', 'min:1'],
            'api_ids.*' => ['required', 'integer', 'exists:discovered_apis,id'],
            'test_keys' => ['nullable', 'array'],
            'test_keys.*' => ['string', 'exists:security_test_definitions,key'],
            'engine' => ['nullable', 'string', 'in:custom,zap,all'],
            // Assessment mode is additive. Omitted values keep the current
            // read-only, explicitly-approved behaviour (safe_active).
            'mode' => ['nullable', 'string', 'in:passive,safe_active,deep'],
            'approved' => ['required', 'boolean'],
            'rate_limit_per_second' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
            'max_requests' => ['nullable', 'integer', 'min:1', 'max:500'],
            'allow_http' => ['nullable', 'boolean'],
            // Optional context for BOLA/BFLA checks (explicit; no guessing).
            'bola_object_id' => ['nullable', 'string', 'max:255'],
            'bola_expect_denied' => ['nullable', 'boolean'],
            'bfla_expect_denied' => ['nullable', 'boolean'],
            'required_role' => ['nullable', 'string', 'max:120'],
        ];
    }
}
