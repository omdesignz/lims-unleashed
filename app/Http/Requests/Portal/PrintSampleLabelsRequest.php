<?php

namespace App\Http\Requests\Portal;

use App\Support\PortalSampleLabelPdf;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PrintSampleLabelsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('portal') !== null && ! $this->session()->has('impersonate');
    }

    protected function getRedirectUrl(): string
    {
        return route('portal.requests.labels', $this->route('id'));
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('rows'))) {
            $this->merge(['rows' => explode(',', $this->input('rows'))]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'format' => ['sometimes', 'string', Rule::in(array_keys(PortalSampleLabelPdf::FORMATS))],
            'start' => ['sometimes', 'integer', 'min:1', 'max:'.PortalSampleLabelPdf::PER_SHEET],
            'rows' => ['sometimes', 'array', 'list', 'min:1'],
            'rows.*' => ['bail', 'integer', 'min:1', 'distinct'],
            'edition' => ['sometimes', 'string', 'size:64'],
        ];
    }
}
