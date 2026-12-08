<?php

namespace App\Http\Requests;

use App\Models\Environment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AssessmentCredentialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isCreate = $this->isMethod('post');

        return [
            'project_id' => $isCreate ? ['required', 'integer', 'exists:projects,id'] : ['sometimes', 'required', 'integer', 'exists:projects,id'],
            'environment_id' => ['nullable', 'integer', 'exists:environments,id'],
            'name' => ['required', 'string', 'max:150'],
            'auth_type' => ['required', 'string', Rule::in(['api_key_header', 'bearer', 'basic', 'custom_header'])],
            'header_name' => ['nullable', 'string', 'max:100'],
            'secret' => $isCreate ? ['required', 'string', 'min:1', 'max:10000'] : ['sometimes', 'nullable', 'string', 'min:1', 'max:10000'],
            'description' => ['nullable', 'string', 'max:2000'],
            'meta' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->filled('environment_id')) {
                return;
            }

            $projectId = $this->input('project_id', $this->route('assessment_credential')?->project_id);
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
