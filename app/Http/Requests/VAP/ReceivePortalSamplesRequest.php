<?php

namespace App\Http\Requests\VAP;

use App\Services\PortalSampleLabels;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceivePortalSamplesRequest extends FormRequest
{
    public const TYPES = [
        'ROTINA' => 'Rotina',
        'MATERIA_PRIMA' => 'Matéria-prima',
        'PRODUTO_ACABADO' => 'Produto acabado',
        'ESTABILIDADE' => 'Estabilidade',
        'CONTRAPROVA' => 'Contraprova',
        'INTERLABORATORIAL' => 'Interlaboratorial',
        'RETENCAO' => 'Retenção',
    ];

    public function authorize(): bool
    {
        return $this->user()?->can('add_samples') && ! $this->session()->has('impersonate');
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'string', 'size:64'],
            'rows' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'rows.*' => ['bail', 'integer', 'min:0', 'distinct'],
            'codes' => ['sometimes', 'array', 'list', 'min:1', 'max:50'],
            'codes.*' => ['bail', 'string', 'max:80', 'regex:'.PortalSampleLabels::PATTERN, 'distinct'],
            'received' => ['accepted'],
            'sample_type' => ['required', Rule::in(array_keys(self::TYPES))],
            'collection_type' => ['required', Rule::in(['direct', 'programmed'])],
            'conditioning_status' => ['required', Rule::in(['accepted', 'restricted'])],
            'integrity_observations' => ['required_if:conditioning_status,restricted', 'nullable', 'string', 'max:2000'],
            'chain_of_custody_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'rows.required' => 'Assinale as amostras recebidas.',
            'rows.max' => 'Registe até 50 amostras de cada vez.',
            'received.accepted' => 'Confirme a recepção física das amostras seleccionadas.',
            'conditioning_status.required' => 'Indique o estado das amostras recebidas.',
            'integrity_observations.required_if' => 'Registe a razão da restrição.',
        ];
    }
}
