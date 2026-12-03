<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DiscoveredApiFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'environment_id' => ['nullable', 'integer', 'exists:environments,id'],
            'gateway_connection_id' => ['nullable', 'integer', 'exists:gateway_connections,id'],
            'status' => ['nullable', 'string', Rule::in(['active', 'disabled', 'removed_from_gateway'])],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
