<?php

namespace App\Http\Requests;

use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CertificateRevisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can('validate_quality_certificates')
            && $this->user()->can('view_quality_certificates');
    }

    /** @return array<string, mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        $risk = ['required', 'in:LOW,MEDIUM,HIGH,CRITICAL'];
        $section = ['required', 'string', 'max:100'];
        $actor = ['required', 'integer', Rule::in([$this->user()->id])];
        $rules = [
            'context_lab_id' => [Rule::requiredIf($this->hasHeader('X-Inertia')), 'integer', Rule::in([$access->activeLabId()])],
            'expected_version' => [Rule::requiredIf($this->hasHeader('X-Inertia')), 'string', 'size:64'],
        ];

        if ($this->routeIs('*.restore')) {
            return $rules + [
                'confirmed' => ['required', 'accepted'],
                'restore_reason' => ['required', 'string', 'min:20', 'max:1000'],
                'approval_data' => ['required', 'array:approved_by_id,iso_section,change_category,risk_assessment,restore_scope,selected_fields'],
                'approval_data.approved_by_id' => $actor,
                'approval_data.iso_section' => $section,
                'approval_data.risk_assessment' => ['sometimes', ...$risk],
                'approval_data.change_category' => ['required', 'in:CORRECTION,REISSUE,EMERGENCY,REGULATORY'],
                'approval_data.restore_scope' => ['sometimes', 'in:FULL,SELECTIVE'],
                'approval_data.selected_fields' => ['required_if:approval_data.restore_scope,SELECTIVE', 'array', 'max:2'],
                'approval_data.selected_fields.*' => ['distinct', 'in:obs,extra_data'],
            ];
        }

        return $rules + [
            'change_type' => ['required', 'in:UPDATED,CORRECTED,REISSUED,WITHDRAWN'],
            'change_reason' => ['required', 'string', 'min:10', 'max:1000'],
            'iso_section' => $section,
            'risk_assessment' => $risk,
            'approved_by_id' => $actor,
            'fields' => ['required_unless:change_type,WITHDRAWN,REISSUED', 'array:obs,extra_data'],
            'fields.obs' => ['nullable', 'string', 'max:5000'],
            'fields.extra_data' => ['nullable', 'string', 'max:20000', 'json', 'starts_with:{'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'context_lab_id.in' => 'O laboratório mudou. Volte a abrir o boletim.',
            'expected_version.required' => 'Volte a abrir o boletim para confirmar a versão em vigor.',
            'approved_by_id.in' => 'Confirme a revisão com a sua própria conta.',
            'approval_data.approved_by_id.in' => 'Confirme a reposição com a sua própria conta.',
            'fields.required_unless' => 'Indique a alteração que pretende registar.',
            'fields.array' => 'A revisão só permite alterar observações e dados adicionais.',
            'fields.extra_data.json' => 'Introduza um objecto JSON válido.',
            'fields.extra_data.starts_with' => 'Os dados adicionais devem ser um objecto JSON.',
        ];
    }
}
