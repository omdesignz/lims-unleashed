<?php

namespace App\Http\Requests;

use App\Models\Complaint;
use App\Services\SampleLaboratoryAccess;
use App\Support\ComplaintQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreComplaintRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()?->can('add_occurrences');
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'context_lab_id' => ['sometimes', 'required', 'integer', Rule::in([app(SampleLaboratoryAccess::class)->activeLabId()])],
            'category' => ['sometimes', Rule::in(array_keys(Complaint::CATEGORIES))],
            'expected_outcome' => ['nullable', 'string', 'max:2000'],
            'subject_reference' => ['nullable', 'string', 'max:255'],
            ...ComplaintWorkRequest::attachments(),
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            'severity' => ['required', Rule::in(ComplaintQuery::SEVERITIES)],
            'confidentiality_level' => ['required', Rule::in(['public', 'internal', 'confidential', 'restricted'])],
            'reported_by_name' => ['required', 'string', 'max:255'],
            'reported_by_email' => ['nullable', 'email', 'max:255'],
            'received_at' => ['nullable', 'date', 'before_or_equal:now'],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->whereNull('deleted_at')->where('customer_id', $this->integer('customer_id'))],
            'assigned_to_id' => ['nullable', 'integer', Rule::exists('lab_user', 'user_id')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())],
            'related_request_id' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'title' => 'assunto',
            'description' => 'descrição',
            'severity' => 'severidade',
            'reported_by_name' => 'nome de quem reclama',
            'reported_by_email' => 'e-mail',
            'received_at' => 'data de recepção',
            'customer_id' => 'cliente',
            'assigned_to_id' => 'responsável',
        ];
    }
}
