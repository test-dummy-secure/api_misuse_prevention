<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EnvironmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'base_url' => ['nullable', 'url', 'max:500'],
            'description' => ['nullable', 'string', 'max:5000'],
            'approval_status' => ['sometimes', 'string', Rule::in(['pending', 'approved', 'rejected'])],
            'allow_active_testing' => ['sometimes', 'boolean'],
            'risk_level' => ['sometimes', 'string', Rule::in(['unknown', 'low', 'medium', 'high', 'critical'])],
        ];
    }
}
