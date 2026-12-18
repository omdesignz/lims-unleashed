<?php

namespace App\Http\Requests;

use App\Models\CreditNote;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreditNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can('add_credit_notes');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'context_lab_id' => ['required', 'integer', Rule::in([$this->attributes->get('proposal_laboratory_id')])],
            'invoice_id' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'string', 'size:64'],
            'reason' => ['required', Rule::in([CreditNote::REASON_RECTIFICATION, CreditNote::REASON_CANCELATION])],
            'internal_ref' => ['nullable', 'string', 'max:255'],
            'obs' => ['nullable', 'string', 'max:5000'],
            'items' => ['required_if:reason,R', 'prohibited_if:reason,A', 'array', 'list', 'max:500'],
            'items.*' => ['required', 'array:invoice_item_id,mode,value,obs'],
            'items.*.invoice_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.mode' => ['required', 'in:quantity,amount'],
            'items.*.value' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,8}(\.\d{1,2})?\z/'],
            'items.*.obs' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'context_lab_id.*' => 'O laboratório activo mudou. Reabra a nota no laboratório correcto.',
            'revision.*' => 'Volte a seleccionar a factura para actualizar o saldo.',
            'items.required_if' => 'Seleccione pelo menos um artigo a creditar.',
            'items.prohibited_if' => 'A anulação abrange todos os artigos da factura original.',
            'items.*.invoice_item_id.distinct' => 'Cada artigo só pode aparecer uma vez na nota.',
            'items.*.value.*' => 'Indique um valor positivo com até duas casas decimais.',
        ];
    }
}
