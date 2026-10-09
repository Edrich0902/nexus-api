<?php

namespace App\Http\Requests\Api\V1\Capture;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IdentifyCaptureRequest extends FormRequest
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
        $maxKb = (int) ceil(((int) config('media.collections.capture.max_bytes', 10 * 1024 * 1024)) / 1024);

        return [
            'file' => ['required', 'file', 'max:'.$maxKb, 'mimetypes:'.implode(',', config('media.allowed_mimes', []))],
            'hint' => ['nullable', 'string', Rule::in(['wine', 'beer', 'spirit', 'book'])],
        ];
    }
}
