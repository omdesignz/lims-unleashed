<?php

namespace App\Http\Requests\VAP;

use App\Services\InternalQualityControlReview;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInternalQualityControlDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('edit_samples') && ! $this->session()->has('impersonate');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in([...array_keys(InternalQualityControlReview::DECISIONS), 'review_completed'])],
            'revision' => ['required', 'string', 'size:64'],
            'notes' => ['required', 'string', 'max:2000'],
            'reference' => ['exclude_unless:decision,review_completed', 'required', 'string', 'max:160'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'revision.required' => 'Actualize a amostra e reveja os resultados antes de confirmar.',
            'notes.required' => 'Registe o fundamento desta decisão.',
            'reference.required' => 'Indique a referência da investigação ou do registo de evidência.',
        ];
    }
}
