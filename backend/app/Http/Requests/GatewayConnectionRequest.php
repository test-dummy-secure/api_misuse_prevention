<?php

namespace App\Http\Requests;

use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class GatewayConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isCreate = $this->isMethod('post');

        return [
            'project_id' => $isCreate
                ? ['required', 'integer', 'exists:projects,id']
                : ['sometimes', 'required', 'integer', 'exists:projects,id'],
            'environment_id' => ['nullable', 'integer', 'exists:environments,id'],
            'type' => ['sometimes', 'string', Rule::in(['apisix'])],
            'name' => ['required', 'string', 'max:150'],
            'management_url' => ['required', 'url', 'max:500'],
            'auth_type' => ['sometimes', 'string', Rule::in(['api_key'])],
            'api_key' => $isCreate
                ? ['required', 'string', 'min:4', 'max:1000']
                : ['sometimes', 'nullable', 'string', 'min:4', 'max:1000'],
            'settings' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->filled('environment_id')) {
                return;
            }

            $connection = $this->route('connection');
            $projectId = $this->input('project_id', $connection?->project_id);

            if (! $projectId) {
                return;
            }

            $belongs = Environment::query()
                ->whereKey($this->integer('environment_id'))
                ->where('project_id', $projectId)
                ->exists();

            if (! $belongs) {
                $validator->errors()->add('environment_id', 'The selected environment does not belong to the project.');
            }
        });
    }
}
