<?php

namespace App\Http\Requests\Api\V1\Capture;

use App\Services\Capture\CaptureService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CommitCaptureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'media_id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'string', Rule::in(CaptureService::COMMIT_KINDS)],
            'rating' => ['nullable', 'numeric', 'min:0.5', 'max:5'],
            'fields' => ['required', 'array'],
            'fields.name' => ['required', 'string', 'max:255'],
            'fields.producer_name' => ['nullable', 'string', 'max:255'],
            'fields.producer' => ['nullable', 'string', 'max:255'],
            'fields.brewery' => ['nullable', 'string', 'max:255'],
            'fields.style' => ['nullable', 'string', 'max:128'],
            'fields.vintage' => ['nullable', 'integer', 'min:1800', 'max:2100'],
            'fields.wine_type' => ['nullable', 'string', 'max:64'],
            'fields.region_name' => ['nullable', 'string', 'max:255'],
            'fields.region' => ['nullable', 'string', 'max:128'],
            'fields.country' => ['nullable', 'string', 'max:128'],
            'fields.category' => ['nullable', 'string', 'max:64'],
            'fields.age_statement' => ['nullable', 'string', 'max:64'],
            'fields.abv' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'fields.ibu' => ['nullable', 'integer', 'min:0', 'max:200'],
            'fields.format' => ['nullable', 'string', 'max:64'],
        ];
    }
}
