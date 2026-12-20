<?php

namespace App\Http\Requests;

use App\Models\VAPLab;
use App\Services\LabNetworkAccess;
use App\Services\SampleLaboratoryAccess;
use App\Support\Agents\AgentAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAgentAccessRequest extends FormRequest
{
    private const MOST_PER_PERSON = 10;

    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can(AgentAccess::USE);
    }

    /** @return array<string, mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        return [
            'context_lab_id' => ['required', 'integer', Rule::in([$access->activeLabId()])],
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'writes' => ['required', 'boolean'],
            'days' => ['required', 'integer', Rule::in(AgentAccess::VALIDITY_DAYS)],
        ];
    }

    /** @return list<callable> */
    public function after(AgentAccess $access, SampleLaboratoryAccess $laboratory): array
    {
        return [function (Validator $validator) use ($access, $laboratory): void {
            $standing = $access->inLaboratory($laboratory->activeLabId())->where('tokenable_id', $this->user()->id)->where('expires_at', '>', now());
            if ((clone $standing)->count() >= self::MOST_PER_PERSON) {
                $validator->errors()->add('name', 'Já tem '.self::MOST_PER_PERSON.' acessos. Termine um que não use antes de criar outro.');
            } elseif ((clone $standing)->where('name', $this->input('name'))->exists()) {
                $validator->errors()->add('name', 'Já tem um acesso com este nome. Dê a cada agente o seu.');
            }
        }];
    }

    public function laboratory(): VAPLab
    {
        return app(LabNetworkAccess::class)->memberships($this->user())->firstWhere('id', $this->integer('context_lab_id'));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'context_lab_id.in' => 'O laboratório activo mudou. Reabra a página no laboratório correcto.',
            'name.required' => 'Dê um nome ao agente, para o reconhecer mais tarde.',
            'days.in' => 'Escolha uma das validades da lista.',
        ];
    }
}
