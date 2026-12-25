<?php

namespace App\Http\Requests\VAP;

use Illuminate\Foundation\Http\FormRequest;

class ApprovePortalSamplesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('add_samples') && ! $this->session()->has('impersonate');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'string', 'size:64'],
            'confirm_changes' => ['sometimes', 'boolean'],
        ];
    }
}
