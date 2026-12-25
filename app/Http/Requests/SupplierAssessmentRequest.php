<?php

namespace App\Http\Requests;

use App\Models\InventorySupplierAssessment;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SupplierAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assessment = $this->route('supplierAssessment');
        $actor = $this->user();
        if ($this->session()->has('impersonate') || ! $actor->can('view_isuppliers')) {
            return false;
        }
        if ($assessment) {
            abort_unless($assessment->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

            return $actor->can('edit_isuppliers') || ($actor->can('add_isuppliers') && $assessment->assessed_by_user_id === $actor->id);
        }

        return $actor->can('add_isuppliers');
    }

    /** @return array<string,mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        $submit = $this->input('operation') === 'submit';
        $editing = (bool) $this->route('supplierAssessment');
        $follow = $this->input('status') === 'conditional' || $this->filled('corrective_actions') || $this->filled('follow_up_actions') || $this->filled('follow_up_due_at');
        $required = $submit ? 'required' : 'nullable';

        return [
            'operation' => [$editing ? 'required' : 'sometimes', Rule::in(['draft', 'submit'])],
            'context_lab_id' => ['required_with:operation', 'integer', Rule::in([$access->activeLabId()])],
            'revision' => [$editing ? 'required' : 'nullable', 'string', 'size:64'],
            'previous_revision' => ['nullable', 'string', 'size:64'],
            'inventory_item_supplier_id' => ['required', 'integer', Rule::exists('i_suppliers', 'id')->whereNull('deleted_at')],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'assessment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'next_review_at' => [Rule::requiredIf($submit && $this->input('status') !== 'rejected'), 'nullable', 'date_format:Y-m-d', 'after:assessment_date', ...($submit ? ['after:today'] : [])],
            'status' => ['required', Rule::in(array_keys(InventorySupplierAssessment::DECISIONS))],
            'risk_level' => ['required', Rule::in(array_keys(InventorySupplierAssessment::RISKS))],
            'supply_scopes' => [$required, 'array', 'list', 'min:1', 'max:3'],
            'supply_scopes.*' => ['required', 'string', 'distinct', Rule::in(array_keys(InventorySupplierAssessment::SCOPES))],
            'scope_notes' => [$required, 'string', 'max:1200'],
            'owner_id' => [$required, 'integer', 'min:1'],
            ...array_fill_keys(array_keys(InventorySupplierAssessment::SCORES), [$required, 'integer', 'between:1,5']),
            'evidence_reference' => ['nullable', 'string', 'max:255'],
            'attachments' => ['nullable', 'array', 'list', 'max:5'],
            'attachments.*' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:10240'],
            'keep_files' => ['sometimes', 'boolean'],
            'strengths' => ['nullable', 'string', 'max:5000'],
            'gaps' => [Rule::requiredIf($submit && $this->input('status') !== 'approved'), 'nullable', 'string', 'max:5000'],
            'corrective_actions' => ['nullable', 'string', 'max:5000'],
            'follow_up_actions' => [Rule::requiredIf($submit && $follow), 'nullable', 'string', 'max:5000'],
            'follow_up_due_at' => [Rule::requiredIf($submit && $follow), 'nullable', 'date_format:Y-m-d',
                ...($submit ? ['after_or_equal:today'] : []), ...($this->filled('next_review_at') ? ['before_or_equal:next_review_at'] : [])],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->input('operation') !== 'submit') {
                return;
            }
            if (! $this->filled('evidence_reference') && ! $this->hasFile('attachments')
                && ! ($this->boolean('keep_files') && data_get($this->route('supplierAssessment'), 'evidence_snapshot.files'))) {
                $validator->errors()->add('evidence_reference', 'Junte a evidência ou indique onde consultar o registo controlado.');
            }
            if ($this->input('status') === 'conditional' && $this->input('risk_level') === 'critical') {
                $validator->errors()->add('status', 'Risco crítico exige aprovação expressa, suspensão ou rejeição.');
            }
        }];
    }

    /** @return array<string,string> */
    public function attributes(): array
    {
        return [
            'scope_notes' => 'âmbito e condições', 'owner_id' => 'responsável', 'next_review_at' => 'próxima revisão',
            'assessment_date' => 'data de avaliação', 'inventory_item_supplier_id' => 'fornecedor', 'supply_scopes' => 'âmbito',
            'risk_level' => 'risco', 'follow_up_due_at' => 'prazo das medidas', 'follow_up_actions' => 'medidas',
            'gaps' => 'lacunas', 'attachments.*' => 'documento', ...InventorySupplierAssessment::SCORES,
        ];
    }
}
