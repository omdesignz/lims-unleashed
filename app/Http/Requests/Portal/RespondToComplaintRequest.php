<?php

namespace App\Http\Requests\Portal;

use App\Http\Requests\ComplaintWorkRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RespondToComplaintRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user('portal')?->email_verified_at !== null;
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        return [
            'operation' => ['required', Rule::in(['comment', 'accept', 'dispute'])],
            'body' => ['nullable', 'required_unless:operation,accept', 'string', 'max:3000'],
            'revision' => ['required', 'string', 'size:64'],
            'seen' => ['sometimes', 'array', 'max:25'],
            'seen.*' => ['integer', 'min:1'],
            'staff_id' => ['prohibited'], 'lab_id' => ['prohibited'], 'status' => ['prohibited'],
            ...ComplaintWorkRequest::attachments(),
        ];
    }

    public function messages(): array
    {
        return [
            'body.required_unless' => 'Indique o que o laboratório deve analisar.',
            'revision.required' => 'Consulte a conversa mais recente antes de responder.',
        ];
    }
}
