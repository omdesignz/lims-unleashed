<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegularizeMissingAnalyticalScopeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('edit_analysis') && $this->user()?->can('approve_results');
    }

    public function rules(): array
    {
        return [
            'source_reference' => ['required', 'string', 'max:500'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'confirmation' => ['required', 'accepted'],
            'fingerprint' => ['required', 'string', 'size:64'],
        ];
    }
}
