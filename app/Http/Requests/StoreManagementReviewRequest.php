<?php

namespace App\Http\Requests;

use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreManagementReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('add_occurrences') ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'review_date' => ['required', 'date'],
            'scope' => ['nullable', 'string', 'max:255'],
            'summary' => ['nullable', 'string', 'max:20000'],
            'decisions' => ['nullable', 'string', 'max:20000'],
            'risks_and_opportunities' => ['nullable', 'string', 'max:20000'],
            'improvements' => ['nullable', 'string', 'max:20000'],
            'conducted_by_id' => ['nullable', 'integer', Rule::exists('lab_user', 'user_id')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['review_date' => 'data', 'scope' => 'âmbito', 'conducted_by_id' => 'quem conduz'];
    }
}
