<?php

namespace App\Http\Requests;

use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransitionNonConformityRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        abort_unless((int) $this->route('nonConformity')->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

        return ! $this->session()->has('impersonate')
            && $this->user()->can($this->route('transition').'_non_conformities');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return self::transitionRules($this->route('transition'), $this->route('nonConformity')->tracksActions());
    }

    /** @return array<string, array<int, mixed>> */
    public static function transitionRules(string $transition, bool $tracked = false): array
    {
        $assessing = $tracked && $transition === 'verify';

        return [
            'request_id' => ['required', 'uuid'],
            'workflow_revision' => ['required', 'integer', 'min:0'],
            'evidence' => [Rule::requiredIf(! $assessing && in_array($transition, ['resolve', 'verify', 'reopen'], true)), 'nullable', 'string', 'max:20000', 'regex:/\S/u'],
            'attachment_files' => ['nullable', 'array', 'max:10'],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
            ...($assessing ? [
                'checks' => ['required', 'array', 'list', 'min:1', 'max:100'],
                'checks.*' => ['required', 'array:action_id,outcome,evidence'],
                'checks.*.action_id' => ['required', 'integer', 'distinct', 'min:1'],
                'checks.*.outcome' => ['required', Rule::in(['effective', 'ineffective'])],
                'checks.*.evidence' => ['required', 'string', 'regex:/\S/u', 'max:5000'],
                'source_revision' => ['nullable', 'string', 'size:64'],
                'closure_steps' => ['sometimes', 'integer', 'in:2,3'],
            ] : ['checks' => ['missing'], 'source_revision' => ['missing']]),
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'checks.required' => 'Registe o resultado de cada acção.',
            'checks.*.outcome.required' => 'Indique se a acção foi eficaz.',
            'checks.*.evidence.required' => 'Indique o resultado observado e a evidência utilizada.',
            'evidence.required' => 'Registe a evidência desta etapa.',
        ];
    }
}
