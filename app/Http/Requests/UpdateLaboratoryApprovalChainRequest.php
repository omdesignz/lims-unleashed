<?php

namespace App\Http\Requests;

use App\Models\VAPLab;
use App\Services\LabNetworkAccess;
use App\Support\LaboratoryApprovalFlows;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLaboratoryApprovalChainRequest extends FormRequest
{
    /**
     * The approval flows are part of the laboratory's quality system: only a
     * member of that laboratory who may change the settings can change them.
     */
    public function authorize(): bool
    {
        $lab = $this->route('lab');
        $user = $this->user();

        if ($user === null || ! $lab instanceof VAPLab || $lab->trashed() || ! $user->can('edit_settings')) {
            return false;
        }

        return $user->hasRole('admin') || app(LabNetworkAccess::class)->memberships($user)->contains('id', $lab->id);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = ['flows' => ['required', 'array', 'min:1', 'array:'.implode(',', array_keys(LaboratoryApprovalFlows::FLOWS))]];
        foreach (LaboratoryApprovalFlows::FLOWS as $flow => $definition) {
            $rules["flows.$flow"] = ['sometimes', 'required', 'integer', Rule::enum($definition['enum'])];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'flows.required' => 'Escolha como cada fluxo é aprovado.',
            'flows.array' => 'Escolha como cada fluxo é aprovado.',
            'flows.min' => 'Escolha como cada fluxo é aprovado.',
            'flows.*.required' => 'Escolha uma das opções.',
            'flows.*.integer' => 'Escolha uma das opções.',
            'flows.*.enum' => 'Escolha uma das opções.',
        ];
    }
}
