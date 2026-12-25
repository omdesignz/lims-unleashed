<?php

namespace App\Http\Requests\VAP;

use Illuminate\Foundation\Http\FormRequest;

class ScanSampleLabelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('add_samples') && ! $this->session()->has('impersonate');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['code' => ['bail', 'required', 'string', 'max:80']];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(preg_replace('/\s+/', '', $this->input('code')))]);
        }
    }
}
