<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewDiscoveredApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_slugs' => ['sometimes', 'array', 'max:10'],
            'category_slugs.*' => ['string', 'distinct', 'exists:api_categories,slug'],
            'exposure' => ['sometimes', 'string', Rule::in(['internal', 'external', 'unknown'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
