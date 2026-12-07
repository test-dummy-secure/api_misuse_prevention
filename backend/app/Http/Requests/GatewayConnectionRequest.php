<?php

namespace App\Http\Requests;

use App\Models\Environment;
use App\Services\Gateway\GatewayAdapterRegistry;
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
        $types = app(GatewayAdapterRegistry::class)->supportedTypes();
        $type = (string) ($this->input('type') ?: ($this->route('connection')?->type ?? 'apisix'));
        $authType = (string) ($this->input('auth_type') ?: $this->defaultAuthType($type));

        $rules = [
            'project_id' => $isCreate
                ? ['required', 'integer', 'exists:projects,id']
                : ['sometimes', 'required', 'integer', 'exists:projects,id'],
            'environment_id' => ['nullable', 'integer', 'exists:environments,id'],
            'type' => ['sometimes', 'string', Rule::in($types)],
            'name' => ['required', 'string', 'max:150'],
            'management_url' => [$this->managementUrlRequired($type, $isCreate) ? 'required' : 'nullable', 'url', 'max:500'],
            'auth_type' => ['sometimes', 'string', Rule::in(['api_key', 'aws_access_key'])],
            'settings' => ['sometimes', 'nullable', 'array'],
            'settings.region' => ['sometimes', 'nullable', 'string', 'max:80'],
            'settings.api_id' => ['sometimes', 'nullable', 'string', 'max:128'],
            'settings.stage' => ['sometimes', 'nullable', 'string', 'max:128'],
            'settings.protocol_type' => ['sometimes', 'nullable', 'string', Rule::in(['http_v2'])],
            'settings.endpoint' => ['sometimes', 'nullable', 'url', 'max:500'],
        ];

        if ($authType === 'aws_access_key' || $type === 'aws_api_gateway') {
            $rules['access_key_id'] = $isCreate
                ? ['required', 'string', 'min:8', 'max:256']
                : ['sometimes', 'nullable', 'string', 'min:8', 'max:256'];
            $rules['secret_access_key'] = $isCreate
                ? ['required', 'string', 'min:8', 'max:256']
                : ['sometimes', 'nullable', 'string', 'min:8', 'max:256'];
            $rules['session_token'] = ['sometimes', 'nullable', 'string', 'min:8', 'max:4096'];
            $rules['settings.region'] = $isCreate
                ? ['required', 'string', 'max:80']
                : ['sometimes', 'required', 'string', 'max:80'];
            $rules['settings.api_id'] = $isCreate
                ? ['required', 'string', 'max:128']
                : ['sometimes', 'required', 'string', 'max:128'];
        } else {
            $rules['api_key'] = $isCreate
                ? ['required', 'string', 'min:4', 'max:1000']
                : ['sometimes', 'nullable', 'string', 'min:4', 'max:1000'];
        }

        return $rules;
    }

    private function defaultAuthType(string $type): string
    {
        return match ($type) {
            'aws_api_gateway' => 'aws_access_key',
            default => 'api_key',
        };
    }

    private function managementUrlRequired(string $type, bool $isCreate): bool
    {
        if ($type === 'aws_api_gateway') {
            return false;
        }

        return true;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $connection = $this->route('connection');
            $type = (string) ($this->input('type') ?: ($connection?->type ?? 'apisix'));

            if ($this->filled('type')) {
                $registry = app(GatewayAdapterRegistry::class);
                if ($registry->capability($type) && ! $registry->isImplemented($type)) {
                    $validator->errors()->add('type', "Gateway type [{$type}] is registered but not yet implemented in this build.");
                }
            }

            if ($type === 'aws_api_gateway') {
                $settings = is_array($this->input('settings')) ? $this->input('settings') : [];
                $existingSettings = is_array($connection?->settings) ? $connection->settings : [];
                $region = trim((string) ($settings['region'] ?? $existingSettings['region'] ?? ''));
                $apiId = trim((string) ($settings['api_id'] ?? $existingSettings['api_id'] ?? ''));

                if ($region === '') {
                    $validator->errors()->add('settings.region', 'AWS region is required for AWS API Gateway connections.');
                }

                if ($apiId === '') {
                    $validator->errors()->add('settings.api_id', 'AWS API ID is required for AWS API Gateway connections.');
                }

                $authType = (string) ($this->input('auth_type') ?: ($connection?->auth_type ?? 'aws_access_key'));
                if ($authType !== 'aws_access_key') {
                    $validator->errors()->add('auth_type', 'AWS API Gateway connections must use aws_access_key authentication.');
                }
            }

            if (! $this->filled('environment_id')) {
                return;
            }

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
