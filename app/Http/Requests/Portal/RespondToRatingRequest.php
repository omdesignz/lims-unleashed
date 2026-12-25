<?php

namespace App\Http\Requests\Portal;

use App\Http\Requests\ComplaintWorkRequest;
use App\Models\Complaint;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RespondToRatingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user('portal')?->email_verified_at !== null;
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        return [
            'operation' => ['required', Rule::in(['accept', 'request', 'complaint'])],
            'revision' => ['required', 'string', 'size:64'],
            'body' => ['nullable', 'required_if:operation,request,complaint', 'string', 'max:3000'],
            'lab_id' => ['prohibited'], 'owner_id' => ['prohibited'], 'status' => ['prohibited'],
            'complaint_id' => ['prohibited'], 'subject_request_id' => ['prohibited'],
            ...($this->input('operation') === 'complaint' ? [
                'title' => ['required', 'string', 'max:255'],
                'complaint_category' => ['required', Rule::in(array_keys(Complaint::CATEGORIES))],
                'contact' => ['required', 'string', 'max:255'],
                'expected_outcome' => ['nullable', 'string', 'max:2000'],
                ...ComplaintWorkRequest::attachments(),
            ] : []),
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'body.required_if' => 'Indique o que o laboratório deve analisar.',
            'title.required' => 'Indique o assunto da reclamação.',
            'contact.required' => 'Indique um telefone de contacto.',
        ];
    }
}
