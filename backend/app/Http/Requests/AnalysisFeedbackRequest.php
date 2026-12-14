<?php

namespace App\Http\Requests;

use App\Services\Analysis\TermCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AnalysisFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'rating' => ['required', 'integer', Rule::in([1, -1])],
            'field_key' => ['nullable', 'string', Rule::in(TermCatalog::keys())],
            'comment' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
