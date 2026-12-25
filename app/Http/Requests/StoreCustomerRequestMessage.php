<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerRequestMessage extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->session()->has('impersonate')) {
            return false;
        }

        return $this->routeIs('portal.*')
            ? $this->user('portal')?->email_verified_at !== null
            : $this->user('web')?->can('edit_customer_requests') === true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:3000'],
            'correction' => $this->routeIs('portal.*') ? ['prohibited'] : ['sometimes', 'array:revision,row'],
            'correction.revision' => ['required_with:correction', 'string', 'size:64'],
            'correction.row' => ['nullable', 'integer', 'min:0'],
            'seen' => ['sometimes', 'array', 'max:25'],
            'seen.*' => ['integer', 'min:1'],
            'staff_id' => ['prohibited'],
            'customer_request_id' => ['prohibited'],
            'lab_id' => ['prohibited'],
            'warehouse_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'body.required' => 'Escreva uma mensagem antes de enviar.',
            'body.max' => 'A mensagem pode ter até 3000 caracteres.',
        ];
    }
}
